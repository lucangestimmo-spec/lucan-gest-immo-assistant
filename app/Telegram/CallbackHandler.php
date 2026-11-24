<?php

namespace App\Telegram;

use App\Mailbox\ComposeFlow;
use App\Mailbox\MailActions;
use App\Models\StrategyVersion;
use App\Models\Task;
use App\Services\Awaiting;
use App\Services\TaskActions;
use App\Services\Telegram;

/**
 * Clics sur les boutons sous les messages.
 *   t:{id}:done | p1h | ptom | pdate | drop   (tâches)
 *   s:{id}:ok | no | show                      (propositions de stratégie)
 *   m:{draftId}:send | fix | self | skip | done (réponses aux mails)
 *   v:{mailId}:draft | seen                    (mail sans réponse proposée)
 *   ct:{mailId}:{index|x}                      (choix du destinataire d'un nouveau mail)
 *   pj:{mailId}:{fileId|all}                   (choix de la pièce jointe)
 */
class CallbackHandler
{
    public function __construct(private Telegram $telegram, private TaskActions $actions, private MailActions $mails, private ComposeFlow $compose) {}

    public function handle(array $callback): void
    {
        $data = (string) ($callback['data'] ?? '');
        $chatId = (int) ($callback['message']['chat']['id'] ?? 0);
        $messageId = (int) ($callback['message']['message_id'] ?? 0);
        [$type, $id, $action] = array_pad(explode(':', $data), 3, null);

        // Réponse immédiate à Telegram (fin du sablier), avant un envoi de mail qui peut prendre quelques secondes.
        $this->telegram->answerCallback($callback['id']);

        $reply = match ($type) {
            't' => $this->task((int) $id, (string) $action),
            's' => $this->strategy((int) $id, (string) $action),
            'm' => $this->mails->handleDraft((int) $id, (string) $action),
            'ct' => $this->compose->chooseContact((int) $id, (string) $action),
            'pj' => $this->compose->chooseFile((int) $id, (string) $action),
            'v' => $action === 'draft' ? $this->mails->requestDraft((int) $id) : $this->mails->markSeen((int) $id),
            default => null,
        };

        // Les boutons disparaissent une fois l'action faite, sauf pour « Voir le texte ».
        if ($reply !== null && $action !== 'show' && $chatId && $messageId) {
            $this->telegram->removeButtons($chatId, $messageId);
        }
        if ($reply) {
            $this->telegram->send($reply);
        }
    }

    private function task(int $id, string $action): ?string
    {
        $task = Task::find($id);
        if (! $task) {
            return 'Tâche introuvable.';
        }
        if (! $task->isOpen()) {
            return 'Cette tâche est déjà close ('.$task->status.').';
        }

        return match ($action) {
            'done' => $this->actions->done($task),
            'p1h' => $this->actions->snooze($task, 60),
            'ptom' => $this->actions->postpone(
                $task,
                now()->addDay()->toDateString(),
                $task->has_time ? $task->due_at?->format('H:i') : null,
            ),
            'pdate' => $this->ask('postpone', $task, 'Pour quand ? (ex. « lundi 10h », « 3 décembre »)'),
            'drop' => $this->ask('drop', $task, 'Pourquoi l\'abandonner ? Une phrase suffit.'),
            default => null,
        };
    }

    private function ask(string $kind, Task $task, string $question): string
    {
        Awaiting::set($kind, ['task' => $task->id]);

        return Telegram::e($task->label())."\n".$question;
    }

    private function strategy(int $id, string $action): ?string
    {
        $version = StrategyVersion::find($id);
        if (! $version || $version->status !== 'proposed') {
            return 'Cette proposition n\'est plus en attente.';
        }

        if ($action === 'ok') {
            $version->activate();

            return "Stratégie v{$version->version} validée et active.";
        }

        if ($action === 'no') {
            $version->update(['status' => 'rejected']);

            return 'Proposition refusée, la stratégie actuelle reste en place.';
        }

        if ($action === 'show') {
            return "<b>Texte proposé</b>\n\n".Telegram::e($version->content);
        }

        return null;
    }
}
