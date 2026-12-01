<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Services\Rachats\Sources\Bodacc;
use App\Services\Rachats\Sources\PublishedAccounts;
use App\Services\Rachats\Sources\RechercheEntreprises;
use App\Services\Rachats\Sources\Website;
use Throwable;

/**
 * Étape 3 de la veille Rachat : fiche, comptes publiés (EBE), procédures passées et site internet
 * de chaque cible avec SIREN ; chiffres de l'annonce pour une annonce anonyme. Une cible n'est
 * enrichie qu'une fois. Le site n'est cherché que si le budget IA du mois le permet.
 */
class Enricher
{
    public function __construct(
        private RechercheEntreprises $companies,
        private PublishedAccounts $accounts,
        private Bodacc $bodacc,
        private Website $website,
        private Budget $budget,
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
            $procedures = collect($this->bodacc->publicationsFor([$target->siren], $since))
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
            [$website, $site] = match (true) {
                $company === null => [null, ['statut' => 'fiche introuvable']],
                ! self::ebeUnknownOrEnough($updates) => [null, ['statut' => 'non cherché (EBE sous le seuil)']],
                default => $this->website($company),
            };
            $updates['website'] = $website;
            $updates['details'] = array_merge((array) $target->details, array_filter([
                'entreprise' => $company,
                'comptes' => $accounts,
                'procedures' => $procedures,
            ], fn ($v) => $v !== null), ['site' => $site]);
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
    public static function ebeUnknownOrEnough(array $figures): bool
    {
        return in_array($figures['ebe_source'], ['inconnu', 'comptes_anciens'], true)
            || $figures['ebe'] === null
            || $figures['ebe'] >= (int) config('veille_entreprises.ebe_min');
    }

    /** @return array{0: ?string, 1: array<string, mixed>} adresse du site et indices relevés */
    private function website(array $company): array
    {
        if (! $this->budget->allows((float) config('veille_entreprises.enrichissement.cout_estime_site_usd'))) {
            return [null, ['statut' => 'budget IA du mois atteint']];
        }
        try {
            $url = $this->website->find($company);
        } catch (Throwable $e) {
            report($e);

            return [null, ['statut' => 'recherche du site en échec']];
        }
        if ($url === null) {
            return [null, ['statut' => 'aucun site trouvé']];
        }

        return [$url, ['statut' => 'lu'] + $this->website->signals($url)];
    }

    private function line(AcquisitionTarget $target): string
    {
        $money = fn (?int $v) => $v === null ? '?' : number_format($v / 1000, 0, ',', ' ').' k€';
        $site = $target->details['site'] ?? [];
        $siteText = $target->website
            ? $target->website.(($site['online_sales'] ?? false) ? ' (vente en ligne)' : ' (sans vente en ligne)')
            : ($site['statut'] ?? 'pas de site');

        return "#{$target->id} {$target->name} : CA {$money($target->revenue)}, EBE {$money($target->ebe)} ({$target->ebe_source}"
            .($target->accounts_year ? " {$target->accounts_year}" : '').") ; site : {$siteText}";
    }
}
