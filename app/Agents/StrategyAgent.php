<?php

namespace App\Agents;

use App\Models\Asset;
use App\Models\Dossier;
use App\Models\Idea;
use App\Models\StrategyVersion;
use App\Services\Claude;
use App\Services\Telegram;

/**
 * Rédige la stratégie initiale à partir de l'entretien, et produit la synthèse mensuelle des opportunités.
 */
class StrategyAgent
{
    public const QUESTIONS = [
        'Où veux-tu être dans 3 ans (revenus mensuels, patrimoine, chiffre d\'affaires) ?',
        'Quelle part de ton temps pour l\'immobilier, et quelle part pour les SaaS ?',
        'Combien d\'heures par semaine as-tu réellement disponibles ?',
        'Ton critère minimum de rentabilité pour une opération immo ? Et pour un SaaS ?',
        'Quel capital peux-tu engager, et quel risque maximum par projet ?',
        'Quels projets en cours sont prioritaires, lesquels sont en pause ?',
        'Qu\'est-ce que tu refuses de faire (types de projets, contraintes) ?',
        'Où veux-tu du patrimoine durable, et où du cash rapide ?',
        'Tes points forts à exploiter, tes points faibles à compenser ?',
        'Qu\'est-ce qui doit être vrai dans 12 mois pour que tu sois satisfait ?',
    ];

    public function __construct(private Claude $claude) {}

    public function questionsMessage(): string
    {
        $list = collect(self::QUESTIONS)->map(fn ($q, $i) => ($i + 1).'. '.Telegram::e($q))->implode("\n");

        return "<b>Entretien stratégie</b>\nRéponds à tout dans un seul message (dictée bienvenue, numérote si tu peux) :\n\n{$list}";
    }

    /** @return array{text: string, buttons: array} */
    public function draftInitial(string $answers): array
    {
        $assets = Asset::all()->map(fn ($a) => "- {$a->name} ({$a->type}) : {$a->description}")->implode("\n");

        $response = $this->claude->message(
            'strategie',
            config('assistant.anthropic.model_smart'),
            "Tu rédiges le document de stratégie de Guillaume Bretillard (SARL Lucan Horizon). Une page maximum, en français, texte brut sans markdown, sections courtes : Cap à 3 ans, Répartition du temps, Critères de décision (chiffrés), Priorités actuelles, Ce qu'on refuse, Actifs à exploiter. N'invente aucun chiffre qu'il n'a pas donné : écris « à préciser ».",
            [['role' => 'user', 'content' => "QUESTIONS\n".implode("\n", self::QUESTIONS)."\n\nRÉPONSES\n{$answers}\n\nACTIFS EXISTANTS\n{$assets}"]],
            [],
            3000,
        );

        $content = $this->claude->text($response['content'] ?? []);
        $version = StrategyVersion::create(['content' => $content, 'reason' => 'Version initiale issue de l\'entretien', 'status' => 'proposed']);

        return [
            'text' => "<b>Proposition de stratégie v1</b>\n\n".Telegram::e($content),
            'buttons' => [[
                ['text' => 'Valider', 'callback_data' => "s:{$version->id}:ok"],
                ['text' => 'Refuser', 'callback_data' => "s:{$version->id}:no"],
            ]],
        ];
    }

    public function monthlySynthesis(): string
    {
        $strategy = StrategyVersion::active();
        $ideas = Idea::where('created_at', '>=', now()->subMonths(3))->get()
            ->map(fn ($i) => '- '.$i->label().' : '.str($i->content)->limit(300))->implode("\n");
        $assets = Asset::all()->map(fn ($a) => "- {$a->name} ({$a->type}) : {$a->description}")->implode("\n");
        $dossiers = Dossier::all()->map(fn ($d) => "- {$d->name} [{$d->status}]")->implode("\n");

        $response = $this->claude->message(
            'synthese-mensuelle',
            config('assistant.anthropic.model_smart'),
            "Tu es l'agent Stratégie de Guillaume. Repère les combinaisons d'idées et d'actifs qui créent une opportunité qu'aucune idée seule ne montre (un outil construit pour un projet qui débloque une idée d'un autre domaine, deux idées qui partagent la même base de clients…). Propose les 3 pistes les plus prometteuses, chacune en 3 lignes : la combinaison, pourquoi maintenant, la première action. Puis une ligne sur ce qu'il faudrait arrêter. Texte brut, sans markdown, en français. Sois direct.",
            [['role' => 'user', 'content' => "STRATÉGIE\n".($strategy?->content ?? '(aucune)')."\n\nACTIFS\n{$assets}\n\nDOSSIERS\n{$dossiers}\n\nIDÉES DES 3 DERNIERS MOIS\n{$ideas}"]],
            [],
            2500,
        );

        return "<b>Synthèse mensuelle des opportunités</b>\n\n".Telegram::e($this->claude->text($response['content'] ?? []));
    }
}
