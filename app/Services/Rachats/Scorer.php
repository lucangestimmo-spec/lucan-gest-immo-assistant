<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Models\StrategyVersion;
use App\Services\Claude;
use Throwable;

/**
 * Étape 4 de la veille Rachat : tri et notation.
 *   1. filtre sans IA : EBE connu sous le seuil, fourchette de fouille sous le seuil, prix hors capacité ;
 *   2. tri par le petit modèle : pertinent ou non (et secteur, département d'une annonce anonyme) ;
 *   3. fiche par le grand modèle (JSON), notes partielles comprises.
 * Le financement et la note sur 100 sont calculés par le code, critère par critère, avec les poids de
 * la config. Une cible écartée est gardée en base (status « ecarte »), jamais montrée.
 */
class Scorer
{
    public function __construct(private Claude $claude, private Classifier $classifier, private Budget $budget) {}

    /**
     * Cibles nouvelles enrichies pas encore notées, ou fouillées depuis leur dernière note.
     *
     * @param  list<int>  $ids  cibles à (re)noter ; vide : celles qui attendent
     * @return array{notees: list<string>, ecartees: list<string>, erreurs: list<string>}
     */
    public function run(array $ids = []): array
    {
        $query = $ids !== []
            ? AcquisitionTarget::whereIn('id', $ids)
            : AcquisitionTarget::where('status', 'nouveau')->whereNotNull('enriched_at')
                ->where(fn ($q) => $q->whereNull('scored_at')->orWhereColumn('dug_at', '>', 'scored_at'));
        $report = ['notees' => [], 'ecartees' => [], 'erreurs' => []];

        foreach ($query->orderBy('id')->get() as $target) {
            if (! $this->budget->allows((float) config('veille_entreprises.notation.cout_estime_tri_usd') + (float) config('veille_entreprises.notation.cout_estime_fiche_usd'))) {
                $report['erreurs'][] = 'budget IA du mois atteint : notation suspendue';

                break;
            }
            try {
                $line = $this->score($target);
                $report[$target->status === 'ecarte' ? 'ecartees' : 'notees'][] = $line;
            } catch (Throwable $e) {
                report($e);
                $report['erreurs'][] = "#{$target->id} {$target->name} : ".$e->getMessage();
            }
        }

        return $report;
    }

    public function score(AcquisitionTarget $target): string
    {
        $label = "#{$target->id} {$target->name}";
        $financing = $this->financing($target);

        $reason = $this->prefilter($target, $financing);
        if ($reason !== null) {
            $this->discard($target, 'filtre', $reason);

            return "{$label} : {$reason}";
        }

        $triage = $this->triage($target);
        if ($triage['secteur'] === 'exclu' || ! $triage['pertinent']) {
            $this->discard($target, 'tri', (string) ($triage['raison'] ?? 'non pertinent'));

            return "{$label} : ".($triage['raison'] ?? 'non pertinent');
        }
        if ($target->siren === null) {
            $department = $target->department ?? (isset($triage['departement']) ? (string) $triage['departement'] : null);
            $target->fill(['sector' => $triage['secteur'], 'department' => $department, 'zone' => $this->classifier->zone($department)]);
            if (! $this->classifier->keepsZone($target->sector, $target->zone)) {
                $this->discard($target, 'filtre', 'hors zone');

                return "{$label} : hors zone";
            }
        }

        $card = $this->card($target, $financing);
        [$score, $breakdown] = $this->points($target, $financing, $card);
        $target->update([
            'score' => $score,
            'scored_at' => now(),
            'details' => array_merge((array) $target->details, ['fiche' => $this->sheet($target, $financing, $card, $score, $breakdown)]),
        ]);

        return "{$label} : {$score}/100";
    }

    /** EBE de référence : publié, de l'annonce ou ancien ; fourchette basse d'une fouille. */
    public static function referenceEbe(AcquisitionTarget $target): ?int
    {
        return $target->ebe_source === 'fouille' ? $target->ebe_low : $target->ebe;
    }

    /**
     * Financement calculé sur l'EBE de référence. Sans prix demandé, le prix est estimé à EBE × multiple
     * (notation.multiple_ebe_defaut) et signalé comme tel.
     *
     * @return array<string, mixed>|null
     */
    private function financing(AcquisitionTarget $target): ?array
    {
        $ebe = self::referenceEbe($target);
        if ($ebe === null) {
            return null;
        }
        $listing = (array) ($target->details['annonce'] ?? []);
        $asked = isset($listing['prix']) ? (int) $listing['prix'] : null;
        $price = $asked ?? (int) round(max(0, $ebe) * (float) config('veille_entreprises.notation.multiple_ebe_defaut'));

        return Financing::fromConfig()->compute($ebe, $price, (int) ($listing['credit_vendeur'] ?? 0))
            + ['prix_retenu' => $price, 'prix_estime' => $asked === null];
    }

    private function prefilter(AcquisitionTarget $target, ?array $financing): ?string
    {
        $min = (int) config('veille_entreprises.ebe_min');

        return match (true) {
            in_array($target->ebe_source, ['comptes_publies', 'annonce'], true) && $target->ebe !== null && $target->ebe < $min => 'EBE connu sous '.($min / 1000).' k€',
            $target->ebe_source === 'fouille' && $target->ebe_high !== null && $target->ebe_high < $min => 'fouille : EBE estimé sous '.($min / 1000).' k€',
            ($financing['finançable'] ?? null) === 'non' && ! $financing['prix_estime'] => 'prix hors capacité de financement',
            default => null,
        };
    }

    private function discard(AcquisitionTarget $target, string $by, string $reason): void
    {
        $target->update([
            'status' => 'ecarte',
            'scored_at' => now(),
            'details' => array_merge((array) $target->details, ['tri' => ['par' => $by, 'raison' => $reason, 'date' => now()->toDateString()]]),
        ]);
    }

    /** @return array{pertinent: bool, secteur: string, departement?: ?string, raison?: string} */
    private function triage(AcquisitionTarget $target): array
    {
        $sectors = collect((array) config('veille_entreprises.secteurs'))
            ->map(fn ($s, $key) => "- {$key} : {$s['detail']}")->implode("\n");
        $result = $this->claude->json(
            'rachats-tri',
            config('assistant.anthropic.model_fast'),
            "Tu fais le premier tri de la veille Rachat de Guillaume Bretillard, qui cherche des entreprises rentables à racheter, améliorables par l'IA, finançables avec un apport de 0,8 à 1,1 M€.\nSecteurs recherchés :\n{$sectors}\nExclus : restauration (restaurants, restauration rapide, franchises de restauration), et toute activité sans valeur reprenable (holding vide, SCI, activité purement personnelle).\nUne entreprise en difficulté n'est pas écartée pour cette seule raison.\nFormat : {\"pertinent\": true ou false, \"secteur\": \"agroalimentaire\" | \"loisirs\" | \"autre\" | \"exclu\", \"departement\": \"numéro si on peut le déduire, sinon null\", \"raison\": \"une phrase\"}",
            $this->summary($target),
            // Le petit modèle réfléchit avant de répondre : la réflexion compte dans cette limite.
            2000,
        );
        $sector = in_array($result['secteur'] ?? null, ['agroalimentaire', 'loisirs', 'autre', 'exclu'], true) ? $result['secteur'] : ($target->sector ?? 'autre');

        return ['pertinent' => (bool) ($result['pertinent'] ?? false), 'secteur' => $target->siren ? ($target->sector ?? $sector) : $sector] + $result;
    }

    /** @return array<string, mixed> fiche du grand modèle, valeurs contrôlées */
    private function card(AcquisitionTarget $target, ?array $financing): array
    {
        $strategy = StrategyVersion::active();
        $indices = implode("\n- ", (array) config('veille_entreprises.potentiel_ia.indices'));
        $pistes = implode(', ', (array) config('veille_entreprises.potentiel_ia.pistes'));
        $money = fn (int $v) => number_format($v / 1000, 0, ',', ' ').' k€';
        $apport = $money((int) config('veille_entreprises.apport.min')).' à '.$money((int) config('veille_entreprises.apport.max'));
        $json = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $result = $this->claude->json(
            'rachats-fiche',
            config('assistant.anthropic.model_smart'),
            <<<PROMPT
Tu rédiges la fiche d'une cible de rachat pour Guillaume Bretillard : repreneur, parcours dans l'agroalimentaire avec Olive et Marius (référencement GMS, gamme apéritif), qui veut moderniser l'entreprise reprise avec l'IA. Ne calcule ni financement ni note globale : le code s'en charge. N'invente aucun chiffre ; appuie-toi sur les faits fournis.
Apport disponible pour un rachat : {$apport}. Ce montant fait foi, même si la stratégie fournie en cite un autre ; la finançabilité est celle du bloc FINANCEMENT.

Potentiel de modernisation par l'IA (0 à 10, 10 = très peu modernisée et très améliorable), indices :
- {$indices}
Cite exactement 3 pistes concrètes parmi : {$pistes}.

Qualité de l'entreprise (0 à 10) : récurrence, clients diversifiés, marque. Murs et synergies (0 à 10) : murs détenus ou vendables, synergies avec ses activités (agroalimentaire, GMS, immobilier).

Format :
{"sous_secteur": "…", "murs": "inclus" | "vendables_a_part" | "non" | "inconnu", "potentiel_ia": 0-10, "raison_potentiel_ia": "1 phrase", "pistes_ia": ["…", "…", "…"], "qualite": 0-10, "raison_qualite": "1 phrase", "murs_synergies": 0-10, "raison_murs_synergies": "1 phrase", "points_forts": ["…"], "points_faibles": ["…"], "synergies": "1 phrase", "prochaine_action": "1 action concrète", "resume": "3 phrases", "confiance": 0 à 1}
PROMPT,
            implode("\n\n", [
                'STRATÉGIE DE GUILLAUME'."\n".($strategy?->content ?? '(aucune stratégie validée)'),
                'MES DÉCISIONS RÉCENTES (exemples)'."\n".($this->examples() ?: '(aucune)'),
                'CIBLE'."\n".$this->summary($target),
                'COMPTES PUBLIÉS'."\n".$json($target->details['comptes'] ?? []),
                'FOUILLE'."\n".$json(array_diff_key((array) ($target->details['fouille'] ?? []), ['faits' => 1])),
                'SITE INTERNET'."\n".$json($target->details['site'] ?? null),
                'PROCÉDURES PASSÉES'."\n".$json($target->details['procedures'] ?? []),
                'FINANCEMENT (calculé)'."\n".$json($financing),
            ]),
            3000,
        );

        $grade = fn ($v) => is_numeric($v) ? max(0, min(10, (int) round($v))) : 0;

        return [
            'sous_secteur' => $result['sous_secteur'] ?? null,
            'murs' => in_array($result['murs'] ?? null, ['inclus', 'vendables_a_part', 'non', 'inconnu'], true) ? $result['murs'] : 'inconnu',
            'potentiel_ia' => $grade($result['potentiel_ia'] ?? null),
            'raison_potentiel_ia' => $result['raison_potentiel_ia'] ?? null,
            'pistes_ia' => array_slice(array_values(array_filter((array) ($result['pistes_ia'] ?? []), 'is_string')), 0, 3),
            'qualite' => $grade($result['qualite'] ?? null),
            'raison_qualite' => $result['raison_qualite'] ?? null,
            'murs_synergies' => $grade($result['murs_synergies'] ?? null),
            'raison_murs_synergies' => $result['raison_murs_synergies'] ?? null,
            'points_forts' => array_values(array_filter((array) ($result['points_forts'] ?? []), 'is_string')),
            'points_faibles' => array_values(array_filter((array) ($result['points_faibles'] ?? []), 'is_string')),
            'synergies' => $result['synergies'] ?? null,
            'prochaine_action' => $result['prochaine_action'] ?? null,
            'resume' => $result['resume'] ?? null,
            'confiance' => is_numeric($result['confiance'] ?? null) ? max(0, min(1, (float) $result['confiance'])) : null,
        ];
    }

    /**
     * Note sur 100, critère par critère (poids de la config).
     *
     * @return array{0: int, 1: list<array{critere: string, points: float, max: int, raison: string}>}
     */
    public function points(AcquisitionTarget $target, ?array $financing, array $card): array
    {
        $weights = (array) config('veille_entreprises.poids');
        $cfg = (array) config('veille_entreprises.notation');
        $ebe = self::referenceEbe($target);

        if ($ebe === null) {
            // EBE inconnu : financement incalculable ; part « prix inconnu » si le prix l'est aussi.
            $priceKnown = isset($target->details['annonce']['prix']);
            $profit = $cfg['ebe_inconnu'];
            $funding = $priceKnown ? $cfg['ebe_inconnu'] : $cfg['part_financement']['prix_inconnu'];
            $profitReason = 'EBE inconnu'.($priceKnown ? '' : ', prix inconnu');
        } else {
            $coef = (float) (config("veille_entreprises.coef_ebe.{$target->ebe_source}") ?? 1.0);
            $profit = min(1, max(0, $ebe / $cfg['ebe_plein'])) * $coef;
            $funding = $cfg['part_financement'][$financing['finançable']];
            $profitReason = 'EBE '.number_format($ebe / 1000, 0, ',', ' ')." k€ ({$target->ebe_source}, coefficient {$coef}), finançable : {$financing['finançable']}"
                .($financing['prix_estime'] ? ' (prix estimé à '.number_format($financing['prix_retenu'] / 1_000_000, 2, ',', ' ').' M€)' : '');
        }
        $zone = $target->zone !== null ? (float) config("veille_entreprises.coef_zone.{$target->zone}") : $cfg['zone_inconnue'];

        $parts = [
            'rentabilite_financement' => [($profit + $funding) / 2, $profitReason],
            'secteur' => [(float) config("veille_entreprises.coef_secteur.{$target->sector}", 0), (string) $target->sector],
            'potentiel_ia' => [$card['potentiel_ia'] / 10, "{$card['potentiel_ia']}/10 : ".($card['raison_potentiel_ia'] ?? '')],
            'qualite' => [$card['qualite'] / 10, "{$card['qualite']}/10 : ".($card['raison_qualite'] ?? '')],
            'zone' => [$zone, $target->zone ?? 'inconnue'],
            'murs_synergies' => [$card['murs_synergies'] / 10, "{$card['murs_synergies']}/10 : ".($card['raison_murs_synergies'] ?? '')],
        ];

        $breakdown = [];
        foreach ($parts as $criterion => [$share, $reason]) {
            $breakdown[] = ['critere' => $criterion, 'points' => round($weights[$criterion] * $share, 1), 'max' => (int) $weights[$criterion], 'raison' => $reason];
        }

        return [(int) round(array_sum(array_column($breakdown, 'points'))), $breakdown];
    }

    /** Fiche au format du brief (étape 4). */
    private function sheet(AcquisitionTarget $target, ?array $financing, array $card, int $score, array $breakdown): array
    {
        $company = (array) ($target->details['entreprise'] ?? []);
        $listing = (array) ($target->details['annonce'] ?? []);
        $birth = $company['oldest_manager_birth_year'] ?? null;

        return [
            'siren' => $target->siren,
            'nom' => $target->name,
            'type_cible' => $target->type,
            'source' => $target->source,
            'secteur' => $target->sector,
            'sous_secteur' => $card['sous_secteur'],
            'departement' => $target->department,
            'ca' => $target->revenue,
            'ebe' => $target->ebe,
            'ebe_annee' => $target->accounts_year,
            'ebe_source' => $target->ebe_source ?? 'inconnu',
            'ebe_fourchette' => $target->ebe_source === 'fouille' ? ['bas' => $target->ebe_low, 'haut' => $target->ebe_high] : null,
            'ebe_a_confirmer' => ($target->details['fouille']['verdict'] ?? null) === 'ebe_a_confirmer',
            'effectif' => $company['headcount_band'] ?? $listing['effectif'] ?? null,
            'age_dirigeant' => $birth ? (int) now()->year - $birth : null,
            'murs' => $card['murs'],
            'prix_annonce' => isset($listing['prix']) ? (int) $listing['prix'] : null,
            // Prix estimé (EBE × multiple) quand l'annonce n'en donne pas.
            'prix_estime' => ($financing['prix_estime'] ?? false) ? $financing['prix_retenu'] : null,
            'date_limite_offre' => $listing['date_limite'] ?? null,
            'financement' => $financing,
            'potentiel_ia' => $card['potentiel_ia'],
            'pistes_ia' => $card['pistes_ia'],
            'score' => $score,
            'detail_score' => $breakdown,
            'points_forts' => $card['points_forts'],
            'points_faibles' => $card['points_faibles'],
            'synergies' => $card['synergies'],
            'prochaine_action' => $card['prochaine_action'],
            'resume' => $card['resume'],
            'confiance' => $card['confiance'],
        ];
    }

    private function summary(AcquisitionTarget $target): string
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
        ]));
    }

    /** Mes décisions récentes, données en exemples (enregistrées à partir de l'étape 6). */
    private function examples(): string
    {
        return AcquisitionTarget::whereNotNull('details->decision')->latest('updated_at')
            ->limit((int) config('veille_entreprises.notation.exemples_max'))->get()
            ->map(fn ($t) => "- {$t->name} ({$t->sector}, {$t->score}/100) : {$t->details['decision']['choix']}".(isset($t->details['decision']['raison']) ? " — {$t->details['decision']['raison']}" : ''))
            ->implode("\n");
    }
}
