<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Models\StrategyVersion;
use App\Services\Claude;
use Throwable;

/**
 * Étape 4 de la veille Rachat : notation des cibles gardées par le tri (Triage), après une éventuelle fouille.
 * Fiche par le grand modèle (JSON), notes partielles comprises ; le financement (Financing) et la note sur
 * 100 sont calculés par le code, critère par critère, avec les poids de la config.
 */
class Scorer
{
    public function __construct(private Claude $claude, private Budget $budget, private Alerts $alerts) {}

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
            : AcquisitionTarget::forSale()->where('status', 'nouveau')->whereNotNull('triaged_at')
                ->where(fn ($q) => $q->whereNull('scored_at')->orWhereColumn('dug_at', '>', 'scored_at'));
        $report = ['notees' => [], 'ecartees' => [], 'erreurs' => []];

        foreach ($query->orderBy('id')->get() as $target) {
            if (! $this->budget->allows((float) config('veille_entreprises.notation.cout_estime_fiche_usd'))) {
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
        $financing = Financing::forTarget($target);

        // Après une fouille : sa fourchette peut écarter la cible.
        $reason = Triage::prefilter($target, $financing);
        if ($reason !== null) {
            Triage::discard($target, 'filtre', $reason);

            return "{$label} : {$reason}";
        }

        $card = $this->card($target, $financing);
        [$score, $breakdown] = $this->points($target, $financing, $card);
        $target->update([
            'score' => $score,
            'scored_at' => now(),
            'details' => array_merge((array) $target->details, ['fiche' => $this->sheet($target, $financing, $card, $score, $breakdown)]),
        ]);
        // Étape 6 : en difficulté, bien notée et avec une date limite d'offre → alerte immédiate.
        $this->alerts->scored($target);

        return "{$label} : {$score}/100";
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
Apport disponible pour un rachat : {$apport}. Ce montant fait foi, même si la stratégie fournie en cite un autre ; la finançabilité est celle du bloc FINANCEMENT (dette financière nette de la cible déjà déduite).
Les identifiants d'annonces BODACC (par exemple A202602273110 dans une URL) sont des numéros d'annonce, pas des dates : la date d'une publication est son champ « date ».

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
                'CIBLE'."\n".Triage::summary($target),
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
        $ebe = Financing::referenceEbe($target);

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

        $score = (int) round(array_sum(array_column($breakdown, 'points')));
        $cap = (int) $cfg['plafond_sans_chiffres'];
        if ($ebe === null && $target->revenue === null && $score > $cap) {
            $breakdown[] = ['critere' => 'plafond', 'points' => (float) ($cap - $score), 'max' => 0, 'raison' => "note plafonnée à {$cap}/100 : EBE et CA inconnus (barème : {$score})"];
            $score = $cap;
        }

        return [$score, $breakdown];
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
            'dette_nette' => $target->details['dette_nette'] ?? null,
            // Sans bilan INPI : « dette nette surestimée (sans trésorerie) ».
            'dette_nette_mention' => $target->details['dette_nette']['note'] ?? null,
            'depot_comptes' => $target->details['depot_comptes']['message'] ?? null,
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

    /** Mes décisions récentes, données en exemples (enregistrées à partir de l'étape 6). */
    private function examples(): string
    {
        return AcquisitionTarget::whereNotNull('details->decision')->latest('updated_at')
            ->limit((int) config('veille_entreprises.notation.exemples_max'))->get()
            ->map(fn ($t) => "- {$t->name} ({$t->sector}, {$t->score}/100) : {$t->details['decision']['choix']}".(isset($t->details['decision']['raison']) ? " — {$t->details['decision']['raison']}" : ''))
            ->implode("\n");
    }
}
