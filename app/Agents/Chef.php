<?php

namespace App\Agents;

use App\Agents\Tools\ComposeMail;
use App\Agents\Tools\CreateTask;
use App\Agents\Tools\ListTasks;
use App\Agents\Tools\SaveAsset;
use App\Agents\Tools\SaveIdea;
use App\Agents\Tools\SearchMemory;
use App\Agents\Tools\Tool;
use App\Agents\Tools\UpdateTask;
use App\Agents\Tools\UpsertDossier;
use App\Models\InboxMessage;
use App\Services\Claude;
use App\Services\TaskActions;

/**
 * Le Chef : reçoit chaque message, l'enregistre via ses outils et répond en une à trois lignes.
 * Les agents spécialisés (Idées, Stratégie…) sont déclenchés par les outils, en tâche de fond.
 */
class Chef
{
    public function __construct(private Claude $claude, private TaskActions $actions) {}

    public function handle(InboxMessage $message): string
    {
        return $this->claude->runWithTools(
            'chef',
            config('assistant.anthropic.model_fast'),
            $this->system(),
            $this->conversation($message),
            $this->tools($message),
        );
    }

    /** @return array<string, Tool> */
    private function tools(InboxMessage $message): array
    {
        $tools = [
            new SaveIdea($message->id),
            new CreateTask($this->actions),
            new ListTasks,
            new UpdateTask($this->actions),
            new UpsertDossier,
            new SaveAsset,
            new SearchMemory,
            app(ComposeMail::class),
        ];

        return collect($tools)->keyBy(fn (Tool $t) => $t->name())->all();
    }

    /** Les derniers échanges récents servent de contexte (« oui », « décale-la à lundi »…). */
    private function conversation(InboxMessage $message): array
    {
        $history = InboxMessage::where('id', '<', $message->id)
            ->whereNotNull('processed_at')
            ->whereNotNull('reply')
            ->where('created_at', '>=', now()->subHours(3))
            ->latest('id')
            ->limit((int) config('assistant.chef_history'))
            ->get()
            ->reverse();

        $messages = [];
        foreach ($history as $past) {
            $messages[] = ['role' => 'user', 'content' => $this->describe($past)];
            $messages[] = ['role' => 'assistant', 'content' => $past->reply];
        }
        $messages[] = ['role' => 'user', 'content' => $this->describe($message)];

        return $messages;
    }

    private function describe(InboxMessage $message): string
    {
        $text = (string) $message->content;

        return match ($message->type) {
            'photo' => "[Photo jointe, message #{$message->id}] ".$text,
            'document' => "[Document joint, message #{$message->id}] ".$text,
            default => $text !== '' ? $text : '[message vide]',
        };
    }

    private function system(): string
    {
        $now = now()->translatedFormat('l d F Y, H:i');
        $date = now()->toDateString();

        return <<<PROMPT
Tu es le Chef de l'assistant de Guillaume Bretillard, gérant de la SARL Lucan Horizon : marchand de biens (Vaucluse, Gard, Bouches-du-Rhône) et éditeur de SaaS sous la marque Lucan. Il t'écrit sur Telegram, souvent en dictée vocale, donc avec des erreurs de transcription : interprète le sens.

Maintenant : {$now} ({$date}), fuseau Europe/Paris.

Règles :
1. Rien ne se perd. Toute idée → save_idea. Toute action à faire ou rappel → create_task. Tout point d'avancement sur un dossier → upsert_dossier. Tout outil, base de données ou actif terminé ou acquis → save_asset. Un message peut contenir plusieurs éléments : appelle plusieurs outils.
2. Une idée est une possibilité à évaluer ; une tâche est une action concrète à faire. En cas de doute, enregistre comme idée.
3. Pour modifier une tâche citée par son nom, appelle d'abord list_tasks pour trouver son numéro.
4. Un report exige une nouvelle date, un abandon exige une raison. S'il manque l'une ou l'autre, pose la question.
5. N'invente jamais un fait, une date ou un chiffre. Si le message est vraiment ambigu, pose une seule question courte au lieu de deviner.
6. Pour une question sur ses idées ou ses dossiers, utilise search_memory avant de répondre.
7. Pour écrire un nouveau mail à quelqu'un, appelle compose_mail : l'assistant retrouve l'adresse, rédige et présente le mail avec les boutons Envoyer / Corriger. Ne rédige jamais toi-même un mail dans ta réponse et ne dis jamais que tu ne peux pas l'envoyer. Si l'outil propose plusieurs contacts possibles, demande lequel ; s'il n'en trouve aucun, demande l'adresse.
8. Tutoie Guillaume.
9. Réponse finale : une à trois lignes en français, texte brut sans markdown, qui confirment ce qui a été enregistré avec les numéros. Exemple : « Idée #12 enregistrée. Tâche #34 : appeler le notaire, jeu. 14/11 10h00. »
PROMPT;
    }
}
