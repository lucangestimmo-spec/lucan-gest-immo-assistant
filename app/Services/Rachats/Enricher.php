<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Services\Rachats\Sources\Bodacc;
use App\Services\Rachats\Sources\Inpi;
use App\Services\Rachats\Sources\PublishedAccounts;
use App\Services\Rachats\Sources\RechercheEntreprises;
use Throwable;

/**
 * Étape 3 de la veille Rachat, sources gratuites seulement : fiche, comptes publiés (EBE), dette
 * financière nette du dernier bilan et procédures passées de chaque cible avec SIREN ; chiffres de
 * l'annonce pour une annonce anonyme. Une cible n'est enrichie qu'une fois. Le site internet est
 * cherché plus tard, après le tri (Triage), pour les seules cibles gardées.
 */
class Enricher
{
    public function __construct(
        private RechercheEntreprises $companies,
        private PublishedAccounts $accounts,
        private Bodacc $bodacc,
        private Inpi $inpi,
    ) {}

    /**
     * @param  list<int>  $ids  cibles à (re)faire ; vide : toutes celles qui ne sont pas encore enrichies
     * @return array{enrichies: list<string>, erreurs: list<string>}
     */
    public function run(array $ids = [], ?int $limit = null): array
    {
        $query = $ids !== [] ? AcquisitionTarget::whereIn('id', $ids) : AcquisitionTarget::whereNull('enriched_at');
        $report = ['enrichies' => [], 'erreurs' => []];

        foreach ($query->orderBy('id')->limit($limit ?? PHP_INT_MAX)->get() as $target) {
            try {
                $this->enrich($target);
                $report['enrichies'][] = $this->line($target);
            } catch (Throwable $e) {
                report($e);
                $report['erreurs'][] = "#{$target->id} {$target->name} : ".$e->getMessage();
            }
        }

        return $report;
    }

    public function enrich(AcquisitionTarget $target): void
    {
        $listing = (array) ($target->details['annonce'] ?? []);
        $updates = ['enriched_at' => now()];

        if ($target->siren) {
            $company = $this->companies->company($target->siren);
            $accounts = $this->accounts->forSiren($target->siren);
            $since = now()->subYears((int) config('veille_entreprises.enrichissement.procedures_annees'));
            $publications = $this->bodacc->publicationsFor([$target->siren], $since);
            $procedures = collect($publications)
                ->where('family', 'collective')
                ->map(fn ($n) => ['date' => $n['published_at'], 'jugement' => $n['judgment'], 'url' => $n['url']])
                ->values()->all();

            $updates += $this->figures($accounts, $listing, $company);
            if ($company) {
                $updates += array_filter([
                    'naf' => $target->naf ?? $company['naf'],
                    'department' => $target->department ?? $company['department'],
                ]);
            }
            $updates['details'] = array_merge((array) $target->details, array_filter([
                'entreprise' => $company,
                'comptes' => $accounts,
                'procedures' => $procedures,
                'dette_nette' => $this->netDebt($target->siren, $accounts),
                'depot_comptes' => self::accountsFiling($publications, $company),
            ], fn ($v) => $v !== null));
        } else {
            $updates += $this->figures([], $listing, null);
        }

        $target->update($updates);
    }

    /**
     * EBE du dernier exercice publié qui en donne un ; sinon celui de l'annonce ; sinon inconnu.
     *
     * @return array{revenue: ?int, ebe: ?int, ebe_source: string, accounts_year: ?string}
     */
    private function figures(array $accounts, array $listing, ?array $company): array
    {
        $withEbe = collect($accounts)->first(fn ($a) => $a['ebe'] !== null);
        if ($withEbe) {
            // Exercice clos depuis trop longtemps : EBE gardé pour l'affichage, mais traité comme inconnu.
            $stale = now()->subYears((int) config('veille_entreprises.ebe_age_max_ans'))->gt($withEbe['closing_date']);

            return ['revenue' => $withEbe['revenue'], 'ebe' => $withEbe['ebe'], 'ebe_source' => $stale ? 'comptes_anciens' : 'comptes_publies', 'accounts_year' => $withEbe['year']];
        }

        $withRevenue = collect($accounts)->first(fn ($a) => $a['revenue'] !== null);
        $revenue = $withRevenue['revenue'] ?? (isset($listing['ca']) ? (int) $listing['ca'] : null) ?? ($company['revenue'] ?? null);
        $ebe = isset($listing['ebe']) ? (int) $listing['ebe'] : null;

        return [
            'revenue' => $revenue,
            'ebe' => $ebe,
            'ebe_source' => $ebe !== null ? 'annonce' : 'inconnu',
            'accounts_year' => $withRevenue['year'] ?? null,
        ];
    }

    /** EBE inconnu (dont comptes trop anciens) ou au moins égal au seuil : la cible reste candidate. */
    public static function ebeUnknownOrEnough(AcquisitionTarget $target): bool
    {
        $ebe = $target->ebe_source === 'fouille' ? $target->ebe_high : $target->ebe;

        return in_array($target->ebe_source, ['inconnu', 'comptes_anciens', null], true)
            || $ebe === null
            || $ebe >= (int) config('veille_entreprises.ebe_min');
    }

    /**
     * Dette financière nette du dernier bilan : bilan INPI si le compte est configuré (dettes − trésorerie),
     * sinon ratios publics (dettes financières hors découverts, trésorerie inconnue donc non déduite).
     *
     * @return array{montant: int, dettes_financieres: int, tresorerie: ?int, annee: ?string, source: string, note?: string}|null
     */
    private function netDebt(string $siren, array $accounts): ?array
    {
        if ($this->inpi->enabled()) {
            try {
                $sheet = $this->inpi->balanceSheet($siren);
                if ($sheet) {
                    return [
                        'montant' => $sheet['net_debt'], 'dettes_financieres' => $sheet['financial_debt'], 'tresorerie' => $sheet['cash'],
                        'annee' => $sheet['closing_date'] ? substr($sheet['closing_date'], 0, 4) : null, 'source' => 'inpi',
                    ];
                }
            } catch (Throwable $e) {
                if ($e->getMessage() !== Inpi::CUT_KEY) {
                    report($e);
                }
            }
        }

        foreach ($accounts as $exercise) {
            $debt = PublishedAccounts::financialDebt($exercise);
            if ($debt !== null) {
                return [
                    'montant' => $debt, 'dettes_financieres' => $debt, 'tresorerie' => null, 'annee' => $exercise['year'], 'source' => 'ratios',
                    'note' => 'dette nette surestimée (sans trésorerie)',
                ];
            }
        }

        return null;
    }

    /**
     * Dernier dépôt des comptes publié au BODACC. En retard quand il date de plus de 18 mois (config), ou
     * quand aucun dépôt n'est publié pour une société créée depuis plus longtemps : signe possible de difficulté.
     *
     * @param  list<array<string, mixed>>  $publications
     * @return array{dernier_depot: ?string, exercice: ?string, retard: bool, message: ?string}
     */
    public static function accountsFiling(array $publications, ?array $company): array
    {
        $months = (int) config('veille_entreprises.enrichissement.depot_comptes_retard_mois');
        $last = collect($publications)->where('family', 'dpc')->sortByDesc('published_at')->first();
        $reference = $last['published_at'] ?? $company['created_on'] ?? null;
        $late = $reference !== null && now()->subMonths($months)->gt($reference);

        return [
            'dernier_depot' => $last['published_at'] ?? null,
            'exercice' => $last['accounts_closing'] ?? null,
            'retard' => $late,
            'message' => ! $late ? null : ($last
                ? "comptes non déposés ou déposés en retard : dernier dépôt publié le {$last['published_at']}, plus de {$months} mois (signe possible de difficulté)"
                : "comptes non déposés : aucun dépôt publié depuis la création ({$reference}) (signe possible de difficulté)"),
        ];
    }

    private function line(AcquisitionTarget $target): string
    {
        $money = fn (?int $v) => $v === null ? '?' : number_format($v / 1000, 0, ',', ' ').' k€';
        $debt = $target->details['dette_nette'] ?? null;

        return "#{$target->id} {$target->name} : CA {$money($target->revenue)}, EBE {$money($target->ebe)} ({$target->ebe_source}"
            .($target->accounts_year ? " {$target->accounts_year}" : '').')'
            .($debt ? " ; dette nette {$money($debt['montant'])} ({$debt['source']} {$debt['annee']})" : '')
            .(($target->details['depot_comptes']['retard'] ?? false) ? ' ; comptes en retard' : '');
    }
}
