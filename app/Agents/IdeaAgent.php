<?php

namespace App\Agents;

use App\Models\Asset;
use App\Models\Dossier;
use App\Models\Idea;
use App\Models\StrategyVersion;
use App\Services\Claude;
use App\Services\Telegram;

/**
 * Agent Idées & Stratégie : croise chaque idée avec la stratégie, l'inventaire des actifs,
 * les dossiers en cours et les idées passées. Peut proposer une mise à jour de la stratégie.
 */
class IdeaAgent
{
    public function __construct(private Claude $claude) {}

    /** @return array{text: string, buttons: ?array} */
    public function evaluate(Idea $idea): array
    {
        $strategy = StrategyVersion::active();

        $result = $this->claude->json(
            'idees',
            config('assistant.anthropic.model_smart'),
            $this->system(),
            $this->prompt($idea, $strategy),
            3000,
        );

        $score = isset($result['note']) ? max(0, min(10, (int) $result['note'])) : null;

        $idea->update([
            'title' => $result['titre'] ?? $idea->title,
            'linked_project' => $result['projet_lie'] ?? null,
            'reusable_assets' => $result['actifs_reutilisables'] ?? [],
            'synergies' => $result['synergies'] ?? null,
            'dispersion_risk' => $result['risque_dispersion'] ?? null,
            'next_action' => $result['prochaine_action'] ?? null,
            'score' => $score,
            'verdict' => $result['verdict'] ?? null,
            'status' => $score !== null && $score >= 7 ? 'a_creuser' : 'nouvelle',
            'evaluated_at' => now(),
        ]);

        $e = fn ($v) => Telegram::e(is_array($v) ? implode(', ', $v) : (string) $v);
        $lines = ["<b>Idée #{$idea->id} — {$e($idea->title)} : {$score}/10</b>"];
        $lines[] = $e($idea->verdict);
        if ($idea->reusable_assets) {
            $lines[] = '<b>Actifs réutilisables</b> : '.$e($idea->reusable_assets);
        }
        if ($idea->synergies) {
            $lines[] = '<b>Synergies</b> : '.$e($idea->synergies);
        }
        if ($idea->dispersion_risk) {
            $lines[] = '<b>Risque de dispersion</b> : '.$e($idea->dispersion_risk);
        }
        if ($idea->next_action) {
            $lines[] = '<b>Prochaine action</b> : '.$e($idea->next_action);
        }

        $buttons = null;
        $proposal = $result['proposition_strategie'] ?? null;
        if (is_array($proposal) && ! empty($proposal['nouveau_texte'])) {
            $version = StrategyVersion::create([
                'content' => $proposal['nouveau_texte'],
                'reason' => $proposal['raison'] ?? null,
                'idea_id' => $idea->id,
                'status' => 'proposed',
            ]);
            $lines[] = "\n<b>Proposition de mise à jour de la stratégie</b>\n".$e($proposal['raison'] ?? '');
            $buttons = [[
                ['text' => 'Valider', 'callback_data' => "s:{$version->id}:ok"],
                ['text' => 'Voir le texte', 'callback_data' => "s:{$version->id}:show"],
                ['text' => 'Refuser', 'callback_data' => "s:{$version->id}:no"],
            ]];
        } elseif (! $strategy) {
            $lines[] = "\nSans stratégie validée, cette note reste provisoire. Lance /strategie_init.";
        }

        return ['text' => implode("\n", $lines), 'buttons' => $buttons];
    }

    private function system(): string
    {
        return <<<'PROMPT'
Tu es l'agent Idées & Stratégie de Guillaume Bretillard (SARL Lucan Horizon, marchand de biens et éditeur de SaaS). Tu évalues chaque nouvelle idée avec franchise : ton rôle est de protéger son temps et de repérer les vraies opportunités, pas de l'encourager par principe.

Méthode :
- Juge l'idée par rapport à la stratégie validée (si elle existe), à ses actifs existants et à ses dossiers en cours.
- Cherche d'abord ce qui est réutilisable : un outil, une base de données, un réseau ou un savoir-faire déjà construit qui rend l'idée moins chère ou plus rapide.
- Signale si l'idée ressemble à une idée passée (cite son numéro).
- Le risque de dispersion compte : une idée moyenne qui prend du temps à un projet prioritaire mérite une note basse.
- Ne propose une mise à jour de la stratégie que si l'idée change vraiment une priorité ou ouvre un axe nouveau. Dans ce cas, réécris la stratégie complète en intégrant le changement.

Format :
{
  "titre": "6 mots max",
  "projet_lie": "nom du projet ou dossier existant le plus proche, ou null",
  "actifs_reutilisables": ["noms d'actifs de l'inventaire"],
  "synergies": "1 à 2 phrases",
  "risque_dispersion": "1 phrase",
  "prochaine_action": "une action concrète de moins de 2 heures pour tester l'idée",
  "note": 0 à 10,
  "verdict": "2 phrases directes",
  "proposition_strategie": null ou {"raison": "1 phrase", "nouveau_texte": "texte complet de la stratégie mise à jour"}
}
PROMPT;
    }

    private function prompt(Idea $idea, ?StrategyVersion $strategy): string
    {
        $assets = Asset::all()->map(fn ($a) => "- {$a->name} ({$a->type}) : {$a->description}")->implode("\n") ?: '(inventaire vide)';
        $dossiers = Dossier::where('status', '!=', 'clos')->get()->map(fn ($d) => "- {$d->name} [{$d->status}]")->implode("\n") ?: '(aucun)';
        $past = Idea::where('id', '!=', $idea->id)->latest()->limit(40)->get()
            ->map(fn ($i) => '- '.$i->label().' — '.$i->created_at->format('m/Y'))->implode("\n") ?: '(aucune)';
        $strategyText = $strategy ? "v{$strategy->version} :\n{$strategy->content}" : '(aucune stratégie validée pour le moment)';

        return <<<TXT
STRATÉGIE ACTUELLE
{$strategyText}

INVENTAIRE DES ACTIFS
{$assets}

DOSSIERS EN COURS
{$dossiers}

IDÉES PASSÉES
{$past}

NOUVELLE IDÉE #{$idea->id}
{$idea->content}
TXT;
    }
}
