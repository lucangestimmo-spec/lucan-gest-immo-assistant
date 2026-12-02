<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Services\Claude;
use App\Services\Rachats\Sources\Inpi;
use App\Services\Rachats\Sources\PublishedAccounts;
use App\Services\Rachats\Sources\RechercheEntreprises;
use App\Services\Rachats\Sources\SectorRatios;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Étape 3 bis de la veille Rachat : fouille d'une cible à gros CA dont l'EBE est inconnu.
 *   1. tous les comptes publiés (et la liste des dépôts INPI si le compte est configuré) ;
 *   2. sociétés liées : holding, autres sociétés du dirigeant ;
 *   3. recherche web par le grand modèle (presse, salons, GMS, offres d'emploi…), plafonnée ;
 *   4. marge d'EBE habituelle du secteur appliquée au CA.
 * Résultat : une fourchette d'EBE (jamais un chiffre unique), sa confiance, les éléments trouvés avec
 * leurs sources et ce qui reste à vérifier. Un EBE récent trouvé en route arrête la fouille.
 */
class Digger
{
    public function __construct(
        private Claude $claude,
        private PublishedAccounts $accounts,
        private RechercheEntreprises $companies,
        private SectorRatios $sectors,
        private Inpi $inpi,
        private Budget $budget,
        private Alerts $alerts,
    ) {}

    /** Gardée par le tri, EBE inconnu (ou trop ancien), et assez grosse : CA au seuil, ou effectif si le CA est inconnu. */
    public function isEligible(AcquisitionTarget $target): bool
    {
        if ($target->triaged_at === null || $target->status !== 'nouveau' || $target->sector === null
            || ! in_array($target->ebe_source, ['inconnu', 'comptes_anciens', null], true)) {
            return false;
        }
        $band = (string) ($target->details['entreprise']['headcount_band'] ?? '');

        return $target->revenue !== null
            ? $target->revenue >= (int) config('veille_entreprises.fouille.ca_min')
            : ctype_digit($band) && $band >= (string) config('veille_entreprises.fouille.tranche_effectif_min');
    }

    /** Fouilles déjà faites ce mois-ci (une par appel du grand modèle « rachats-fouille »). */
    public function countThisMonth(): int
    {
        return AgentRun::where('agent', 'rachats-fouille')->where('created_at', '>=', now()->startOfMonth())->count();
    }

    /**
     * Toutes les cibles éligibles pas encore fouillées, dans la limite du mois : l'agroalimentaire d'abord,
     * puis les CA les plus élevés (CA inconnu en dernier). $limit : nombre maximum de fouilles de ce passage.
     *
     * @return array{fouillees: list<string>, refus: list<string>, erreurs: list<string>}
     */
    public function digEligible(?int $limit = null): array
    {
        $report = ['fouillees' => [], 'refus' => [], 'erreurs' => []];
        $targets = AcquisitionTarget::forSale()->whereNull('dug_at')->whereNotNull('triaged_at')->where('status', 'nouveau')->get()
            ->filter(fn ($t) => $this->isEligible($t))
            ->sortBy([
                fn ($a, $b) => ($b->sector === 'agroalimentaire') <=> ($a->sector === 'agroalimentaire'),
                fn ($a, $b) => ($b->revenue ?? -1) <=> ($a->revenue ?? -1),
            ])
            ->take($limit ?? PHP_INT_MAX);

        foreach ($targets as $target) {
            $result = $this->dig($target);
            $report[$result['statut']][] = $result['ligne'];
            if ($result['statut'] === 'fouillees') {
                $this->alerts->dug($target->refresh());
            }
            if ($result['statut'] === 'refus') {
                break; // limite du mois ou budget : les suivantes attendront
            }
        }

        return $report;
    }

    /**
     * Fouille une cible, même non éligible (demande explicite par /fouiller ou --cible).
     *
     * @return array{statut: string, ligne: string}
     */
    public function dig(AcquisitionTarget $target): array
    {
        $label = "#{$target->id} {$target->name}";
        if ($this->countThisMonth() >= (int) config('veille_entreprises.fouille.max_par_mois')) {
            return ['statut' => 'refus', 'ligne' => "{$label} : limite de ".config('veille_entreprises.fouille.max_par_mois').' fouilles ce mois-ci'];
        }
        if (! $this->budget->allows((float) config('veille_entreprises.fouille.max_usd'))) {
            return ['statut' => 'refus', 'ligne' => "{$label} : budget IA du mois atteint"];
        }

        try {
            $facts = $this->gatherFacts($target);

            // 1. Un EBE récent dans les comptes publiés : pas besoin d'aller plus loin.
            $maxAge = now()->subYears((int) config('veille_entreprises.ebe_age_max_ans'));
            $recent = collect($facts['comptes'])->first(fn ($a) => $a['ebe'] !== null && $maxAge->lte($a['closing_date']));
            if ($recent) {
                $target->update([
                    'ebe' => $recent['ebe'], 'revenue' => $recent['revenue'] ?? $target->revenue,
                    'ebe_source' => 'comptes_publies', 'accounts_year' => $recent['year'], 'dug_at' => now(),
                    'details' => array_merge((array) $target->details, ['fouille' => ['date' => now()->toDateString(), 'verdict' => 'ebe_publie', 'faits' => $facts]]),
                ]);

                return ['statut' => 'fouillees', 'ligne' => "{$label} : EBE publié trouvé ({$recent['year']})"];
            }

            $sectorRange = $this->sectorRange($facts['secteur'], $facts['ca']);
            $analysis = $this->analyze($target, $facts, $sectorRange);
            [$low, $high] = $this->range($analysis, $sectorRange);
        } catch (Throwable $e) {
            report($e);

            return ['statut' => 'erreurs', 'ligne' => "{$label} : ".$e->getMessage()];
        }

        $verdict = self::verdict($low, $high);
        $cost = round($this->budget->costOf(AgentRun::where('agent', 'rachats-fouille')->latest('id')->firstOrFail()), 4);
        if ($cost > (float) config('veille_entreprises.fouille.alerte_cout_usd')) {
            Log::warning("Veille Rachat : la fouille de {$label} a coûté {$cost} \$", ['cible' => $target->id, 'cout_usd' => $cost]);
            $this->alerts->digCost($target, $cost);
        }
        $target->update([
            'ebe' => null,
            'ebe_low' => $low,
            'ebe_high' => $high,
            'ebe_source' => $low !== null ? 'fouille' : $target->ebe_source,
            'dug_at' => now(),
            'details' => array_merge((array) $target->details, ['fouille' => [
                'date' => now()->toDateString(),
                'verdict' => $verdict,
                'fourchette' => $low !== null ? ['bas' => $low, 'haut' => $high] : null,
                'fourchette_secteur' => $sectorRange,
                'confiance' => $analysis['confiance'] ?? 'faible',
                'elements' => array_values(array_filter((array) ($analysis['elements'] ?? []), 'is_array')),
                'a_verifier' => array_values(array_filter((array) ($analysis['a_verifier'] ?? []), 'is_string')),
                'resume' => $analysis['resume'] ?? null,
                'cout_usd' => $cost,
                'faits' => $facts,
            ]]),
        ]);

        return ['statut' => 'fouillees', 'ligne' => "{$label} : ".self::describe($low, $high, $verdict)];
    }

    /** Fourchette basse au seuil : retenue ; haute sous le seuil : écartée ; sinon EBE à confirmer. */
    public static function verdict(?int $low, ?int $high): string
    {
        $min = (int) config('veille_entreprises.ebe_min');

        return match (true) {
            $low === null => 'indetermine',
            $low >= $min => 'retenue',
            $high < $min => 'ecartee',
            default => 'ebe_a_confirmer',
        };
    }

    /** @return array<string, mixed> */
    private function gatherFacts(AcquisitionTarget $target): array
    {
        $company = $target->siren ? $this->companies->company($target->siren) : null;
        $accounts = $target->siren ? $this->accounts->forSiren($target->siren, (int) config('veille_entreprises.fouille.exercices')) : [];

        $filed = [];
        if ($target->siren && $this->inpi->enabled()) {
            try {
                $filed = $this->inpi->filedAccounts($target->siren);
            } catch (Throwable $e) {
                if ($e->getMessage() !== Inpi::CUT_KEY) {
                    report($e);
                }
                $filed = [['erreur' => 'INPI injoignable']];
            }
        }

        $revenue = $target->revenue ?? collect($accounts)->first(fn ($a) => $a['revenue'] !== null)['revenue'] ?? null;

        return [
            'entreprise' => $company,
            'secteur' => $target->naf ?? $company['naf'] ?? null,
            'ca' => $revenue,
            'comptes' => $accounts,
            'depots_inpi' => $filed,
            'societes_liees' => $company ? $this->relatedCompanies($company) : [],
            'annonce' => $target->details['annonce'] ?? null,
            'site' => $target->details['site'] ?? null,
            'procedures' => $target->details['procedures'] ?? [],
        ];
    }

    /**
     * Holding (dirigeant personne morale) et autres sociétés du dirigeant personne physique, avec leurs derniers comptes.
     *
     * @return list<array<string, mixed>>
     */
    private function relatedCompanies(array $company): array
    {
        $found = [];
        foreach ((array) $company['managers'] as $manager) {
            try {
                if (! empty($manager['siren'])) {
                    $found[$manager['siren']] = ['lien' => 'dirigeant : '.$manager['role']] + (array) $this->companies->company($manager['siren']);
                } elseif (! empty($manager['last_name']) && ! empty($manager['first_names']) && ! empty($manager['birth_year'])) {
                    foreach ($this->companies->companiesLedBy($manager['last_name'], $manager['first_names'], $manager['birth_year']) as $other) {
                        $found[$other['siren']] ??= ['lien' => 'même dirigeant : '.$manager['name']] + $other;
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        unset($found[$company['siren']]);

        return collect($found)->take((int) config('veille_entreprises.fouille.societes_liees_max'))
            ->map(function ($c) {
                $latest = $this->accounts->forSiren($c['siren'], 1)[0] ?? null;

                return [
                    'siren' => $c['siren'], 'nom' => $c['name'] ?? null, 'lien' => $c['lien'], 'naf' => $c['naf'] ?? null,
                    'ville' => $c['city'] ?? null, 'comptes' => $latest,
                ];
            })->values()->all();
    }

    /** @return array{bas: int, haut: int, marge: array<string, mixed>}|null */
    private function sectorRange(?string $naf, ?int $revenue): ?array
    {
        $margin = $revenue ? $this->sectors->ebeMargin($naf, $revenue) : null;
        if ($margin === null) {
            return null;
        }

        return [
            'bas' => (int) round($revenue * $margin['low_pct'] / 100),
            'haut' => (int) round($revenue * $margin['high_pct'] / 100),
            'marge' => $margin,
        ];
    }

    /** @return array<string, mixed> */
    private function analyze(AcquisitionTarget $target, array $facts, ?array $sectorRange): array
    {
        $tool = ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => (int) config('veille_entreprises.fouille.recherches_web_max')];

        return $this->claude->json('rachats-fouille', config('assistant.anthropic.model_smart'), $this->system(), $this->prompt($target, $facts, $sectorRange), 4000, [$tool]);
    }

    /**
     * Fourchette retenue : celle du modèle si elle est cohérente, sinon celle du secteur.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function range(array $analysis, ?array $sectorRange): array
    {
        $low = $analysis['fourchette']['bas'] ?? null;
        $high = $analysis['fourchette']['haut'] ?? null;
        if (is_numeric($low) && is_numeric($high) && (int) $low < (int) $high) {
            return [(int) $low, (int) $high];
        }

        return $sectorRange ? [$sectorRange['bas'], $sectorRange['haut']] : [null, null];
    }

    private static function describe(?int $low, ?int $high, string $verdict): string
    {
        if ($low === null) {
            return 'EBE indéterminé (ni CA ni éléments suffisants)';
        }
        $k = fn (int $v) => number_format($v / 1000, 0, ',', ' ').' k€';

        return "EBE estimé entre {$k($low)} et {$k($high)} — ".match ($verdict) {
            'retenue' => 'retenue',
            'ecartee' => 'écartée (gardée en base)',
            default => 'EBE à confirmer',
        };
    }

    private function system(): string
    {
        return <<<'PROMPT'
Tu es l'analyste financier de la veille Rachat de Guillaume Bretillard, repreneur d'entreprises (agroalimentaire d'abord). Pour une entreprise dont l'EBE n'est pas publié, tu estimes une fourchette d'EBE à partir des faits fournis et d'au plus quelques recherches web.

Méthode :
- Pars des faits fournis : comptes publiés (anciens exercices, ratios du bilan quand le compte de résultat est confidentiel), sociétés liées (holding, autres sociétés du dirigeant : dividendes remontés, loyers), annonce, site, procédures passées, et la fourchette du secteur (marge d'EBE habituelle du code NAF appliquée au CA).
- Cherche sur le web : presse locale et spécialisée (LSA, Les Échos, La Provence…), communiqués, salons, prix, référencements en GMS, offres d'emploi (croissance ou difficultés de recrutement), avis clients, présence en magasin.
- Ne cherche rien sur la vie privée du dirigeant : seulement ce qui est public et lié à l'entreprise.
- Chaque élément cite sa source (URL ou « comptes publiés », « fourchette du secteur »…). N'invente aucun chiffre.
- Les identifiants d'annonces BODACC (par exemple A202602273110 dans une URL) sont des numéros d'annonce, pas des dates : la date d'une publication est son champ « date ».
- Donne toujours une fourchette (bas < haut), jamais un chiffre unique. Sans meilleur élément, reprends la fourchette du secteur. Sans CA ni élément, fourchette null.

Format :
{
  "fourchette": {"bas": entier en euros, "haut": entier en euros} ou null,
  "confiance": "faible" | "moyenne" | "bonne",
  "elements": [{"fait": "une phrase", "source": "URL ou nature de la source"}],
  "a_verifier": ["question à poser au cédant ou à l'administrateur"],
  "resume": "2 à 3 phrases"
}
PROMPT;
    }

    private function prompt(AcquisitionTarget $target, array $facts, ?array $sectorRange): string
    {
        $json = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return implode("\n\n", [
            "ENTREPRISE\n{$target->name}".($target->siren ? " (SIREN {$target->siren})" : '').", NAF {$facts['secteur']}, département {$target->department}",
            'FICHE'."\n".$json($facts['entreprise']),
            'CA RETENU'."\n".($facts['ca'] !== null ? $facts['ca'].' €' : 'inconnu'),
            'COMPTES PUBLIÉS (du plus récent au plus ancien)'."\n".$json($facts['comptes']),
            'DÉPÔTS DES COMPTES À L\'INPI'."\n".($facts['depots_inpi'] ? $json($facts['depots_inpi']) : '(non consultés)'),
            'SOCIÉTÉS LIÉES'."\n".$json($facts['societes_liees']),
            'ANNONCE'."\n".$json($facts['annonce']),
            'SITE INTERNET'."\n".$json($facts['site']),
            'PROCÉDURES COLLECTIVES PASSÉES'."\n".$json($facts['procedures']),
            'FOURCHETTE DU SECTEUR'."\n".($sectorRange ? $json($sectorRange) : '(indisponible)'),
        ]);
    }
}
