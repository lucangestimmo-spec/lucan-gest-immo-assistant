<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Services\Claude;
use App\Services\Rachats\Sources\Website;
use Throwable;

/**
 * Tri de la veille Rachat, avant toute dépense importante (site, fouille, fiche) :
 *   1. filtre sans IA : EBE connu sous le seuil, prix demandé hors capacité ;
 *   2. petit modèle : pertinent ou non (et secteur, département d'une annonce anonyme), règle de zone ;
 *   3. pour les cibles gardées avec SIREN : site internet cherché (recherche web), puis qualifié par ses
 *      mentions légales (officiel ou marque probable), si l'EBE est inconnu ou au seuil.
 */
class Triage
{
    public function __construct(private Claude $claude, private Classifier $classifier, private Website $website, private Budget $budget) {}

    /**
     * Cibles enrichies pas encore triées.
     *
     * @param  list<int>  $ids  cibles à (re)trier ; vide : celles qui attendent
     * @return array{gardees: list<string>, ecartees: list<string>, erreurs: list<string>}
     */
    public function run(array $ids = []): array
    {
        $query = $ids !== []
            ? AcquisitionTarget::whereIn('id', $ids)
            : AcquisitionTarget::forSale()->where('status', 'nouveau')->whereNotNull('enriched_at')->whereNull('triaged_at');
        $report = ['gardees' => [], 'ecartees' => [], 'erreurs' => []];

        foreach ($query->orderBy('id')->get() as $target) {
            if (! $this->budget->allows((float) config('veille_entreprises.notation.cout_estime_tri_usd'))) {
                $report['erreurs'][] = 'budget IA du mois atteint : tri suspendu';

                break;
            }
            try {
                $line = $this->triage($target);
                $report[$target->status === 'ecarte' ? 'ecartees' : 'gardees'][] = $line;
            } catch (Throwable $e) {
                report($e);
                $report['erreurs'][] = "#{$target->id} {$target->name} : ".$e->getMessage();
            }
        }

        return $report;
    }

    public function triage(AcquisitionTarget $target): string
    {
        $label = "#{$target->id} {$target->name}";

        $reason = self::prefilter($target, Financing::forTarget($target));
        if ($reason !== null) {
            self::discard($target, 'filtre', $reason);

            return "{$label} : {$reason}";
        }

        $answer = $this->askModel($target);
        if ($answer['secteur'] === 'exclu' || ! $answer['pertinent']) {
            self::discard($target, 'tri', (string) ($answer['raison'] ?? 'non pertinent'));

            return "{$label} : ".($answer['raison'] ?? 'non pertinent');
        }
        if ($target->siren === null) {
            $department = $target->department ?? (isset($answer['departement']) ? (string) $answer['departement'] : null);
            $target->fill(['sector' => $answer['secteur'], 'department' => $department, 'zone' => $this->classifier->zone($department)]);
            if (! $this->classifier->keepsZone($target->sector, $target->zone)) {
                self::discard($target, 'filtre', 'hors zone');

                return "{$label} : hors zone";
            }
        }

        $company = $target->details['entreprise'] ?? null;
        [$website, $site] = match (true) {
            $target->siren === null => [null, null],
            $company === null => [null, ['statut' => 'fiche introuvable']],
            ! Enricher::ebeUnknownOrEnough($target) => [null, ['statut' => 'non cherché (EBE sous le seuil)']],
            ! self::wantsWebsite($target) => [null, ['statut' => 'non cherché (secteur « autre » sans EBE connu au seuil)']],
            default => $this->website($company),
        };
        $target->update([
            'triaged_at' => now(),
            'website' => $website,
            'details' => array_merge((array) $target->details, array_filter(['tri_ia' => $answer['raison'] ?? null, 'site' => $site], fn ($v) => $v !== null)),
        ]);

        return "{$label} : gardée".($site ? ' ; site : '.($website ? "{$website} ({$site['statut']})" : $site['statut']) : '');
    }

    /**
     * Raison d'écarter sans IA : EBE publié ou annoncé sous le seuil, fourchette de fouille sous le seuil,
     * prix DEMANDÉ hors capacité. Un prix estimé n'écarte jamais : il baisse seulement la note.
     */
    public static function prefilter(AcquisitionTarget $target, ?array $financing): ?string
    {
        $min = (int) config('veille_entreprises.ebe_min');
        $minOther = (int) config('veille_entreprises.ebe_min_autre');

        return match (true) {
            $target->sector === 'autre' && in_array($target->ebe_source, ['comptes_publies', 'comptes_anciens', 'annonce'], true)
                && $target->ebe !== null && $target->ebe < $minOther => 'secteur autre : dernier EBE connu sous '.($minOther / 1000).' k€',
            in_array($target->ebe_source, ['comptes_publies', 'annonce'], true) && $target->ebe !== null && $target->ebe < $min => 'EBE connu sous '.($min / 1000).' k€',
            $target->ebe_source === 'fouille' && $target->ebe_high !== null && $target->ebe_high < $min => 'fouille : EBE estimé sous '.($min / 1000).' k€',
            $target->source === 'annonce' && $target->ebe === null && $target->ebe_low === null && $target->revenue !== null
                && $target->revenue < (int) config('veille_entreprises.annonce_ca_min') => 'annonce sans EBE, CA sous '.(config('veille_entreprises.annonce_ca_min') / 1_000_000).' M€',
            ($financing['finançable'] ?? null) === 'non' && ! $financing['prix_estime'] => 'prix hors capacité de financement',
            default => null,
        };
    }

    /**
     * Recherche du site (environ 0,09 $) : agroalimentaire et loisirs ; secteur « autre » seulement avec un EBE
     * connu au seuil. Une annonce anonyme (sans SIREN) n'est jamais cherchée.
     */
    public static function wantsWebsite(AcquisitionTarget $target): bool
    {
        if ($target->siren === null) {
            return false;
        }
        if (in_array($target->sector, (array) config('veille_entreprises.enrichissement.site_secteurs'), true)) {
            return true;
        }

        return $target->sector === 'autre' && $target->ebe !== null && $target->ebe >= (int) config('veille_entreprises.enrichissement.site_ebe_min_autre');
    }

    /** Cible écartée : gardée en base, jamais montrée, avec qui l'a écartée et pourquoi. */
    public static function discard(AcquisitionTarget $target, string $by, string $reason): void
    {
        $target->update([
            'status' => 'ecarte',
            'triaged_at' => $target->triaged_at ?? now(),
            'scored_at' => now(),
            'details' => array_merge((array) $target->details, ['tri' => ['par' => $by, 'raison' => $reason, 'date' => now()->toDateString()]]),
        ]);
    }

    /** @return array{pertinent: bool, secteur: string, departement?: ?string, raison?: string} */
    private function askModel(AcquisitionTarget $target): array
    {
        $sectors = collect((array) config('veille_entreprises.secteurs'))
            ->map(fn ($s, $key) => "- {$key} : {$s['detail']}")->implode("\n");
        $result = $this->claude->json(
            'rachats-tri',
            config('assistant.anthropic.model_fast'),
            "Tu fais le premier tri de la veille Rachat de Guillaume Bretillard, qui cherche des entreprises rentables à racheter, améliorables par l'IA, finançables avec un apport de 0,8 à 1,1 M€.\nSecteurs recherchés :\n{$sectors}\nExclus : restauration (restaurants, restauration rapide, franchises de restauration), et toute activité sans valeur reprenable (holding vide, SCI, activité purement personnelle).\nUne entreprise en difficulté n'est pas écartée pour cette seule raison.\nFormat : {\"pertinent\": true ou false, \"secteur\": \"agroalimentaire\" | \"loisirs\" | \"autre\" | \"exclu\", \"departement\": \"numéro si on peut le déduire, sinon null\", \"raison\": \"une phrase\"}",
            self::summary($target),
            // Le petit modèle réfléchit avant de répondre : la réflexion compte dans cette limite.
            2000,
        );
        $sector = in_array($result['secteur'] ?? null, ['agroalimentaire', 'loisirs', 'autre', 'exclu'], true) ? $result['secteur'] : ($target->sector ?? 'autre');

        return ['pertinent' => (bool) ($result['pertinent'] ?? false), 'secteur' => $target->siren ? ($target->sector ?? $sector) : $sector] + $result;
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

        return [$url, $this->website->inspect($url, $company)];
    }

    /** Résumé de la cible donné aux modèles. */
    public static function summary(AcquisitionTarget $target): string
    {
        $company = (array) ($target->details['entreprise'] ?? []);
        $listing = (array) ($target->details['annonce'] ?? []);

        return implode("\n", array_filter([
            "Nom : {$target->name}".($target->siren ? " (SIREN {$target->siren})" : ' (annonce anonyme)'),
            "Type : {$target->type} ; source : {$target->source}",
            $target->naf ? "NAF : {$target->naf} ; secteur : {$target->sector}" : null,
            $target->department ? "Département : {$target->department}" : null,
            $company ? 'Fiche : '.json_encode(array_intersect_key($company, array_flip(['city', 'headcount_band', 'created_on', 'legal_form', 'oldest_manager_birth_year'])), JSON_UNESCAPED_UNICODE) : null,
            $target->revenue !== null ? "CA : {$target->revenue} €" : null,
            $target->ebe !== null ? "EBE : {$target->ebe} € ({$target->ebe_source}, {$target->accounts_year})" : null,
            $target->ebe_source === 'fouille' ? "EBE estimé : {$target->ebe_low} à {$target->ebe_high} €" : null,
            $listing ? 'Annonce : '.json_encode($listing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            isset($target->details['titre']) ? "Titre : {$target->details['titre']}" : null,
            $target->details['depot_comptes']['message'] ?? null,
            ($target->details['dette_nette']['note'] ?? null) ? 'Dette nette : '.$target->details['dette_nette']['note'] : null,
        ]));
    }
}
