<?php

namespace App\Jobs;

use App\Agents\Chef;
use App\Mailbox\ComposeFlow;
use App\Mailbox\MailActions;
use App\Models\InboxMessage;
use App\Models\Task;
use App\Services\Awaiting;
use App\Services\DateParser;
use App\Services\TaskActions;
use App\Services\Telegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessInboxMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    // La recherche de contact interroge 3 boîtes IMAP : au-delà des 60 s par défaut, le worker était tué (24/11).
    public int $timeout = 240;

    public function __construct(public InboxMessage $message) {}

    public function handle(Chef $chef, Telegram $telegram, TaskActions $actions, DateParser $dates): void
    {
        $reply = null;
        $routed = 'chef';

        $awaiting = Awaiting::get();
        if ($awaiting && $this->message->type === 'text') {
            // null = ce message n'est pas une réponse à la question en attente : il part au Chef.
            $reply = $this->answerAwaiting($awaiting, $actions, $dates);
            $routed = 'awaiting:'.$awaiting['kind'];
        }

        if ($reply === null) {
            $plain = $chef->handle($this->message);
            $reply = Telegram::e($plain);
            $routed = 'chef';
        }

        $this->message->update([
            'routed_to' => $routed,
            'reply' => html_entity_decode(strip_tags($reply), ENT_QUOTES, 'UTF-8'),
            'processed_at' => now(),
            'error' => null,
        ]);

        if ($reply !== '') {
            $telegram->send($reply);
        }
    }

    private function answerAwaiting(array $awaiting, TaskActions $actions, DateParser $dates): ?string
    {
        $text = trim((string) $this->message->content);

        switch ($awaiting['kind']) {
            case 'postpone':
                $task = Task::find($awaiting['task']);
                $parsed = mb_strlen($text) <= 80 ? $dates->parse($text) : ['date' => null, 'time' => null];
                Awaiting::clear();
                if (! $task || ! $parsed['date']) {
                    // Pas une date : on traite le message normalement, la tâche sera relancée.
                    return null;
                }

                return $actions->postpone($task, $parsed['date'], $parsed['time']);

            case 'drop':
                $task = Task::find($awaiting['task']);
                Awaiting::clear();
                if (! $task || mb_strlen($text) > 300) {
                    return null;
                }

                return $actions->drop($task, $text);

            case 'strategy_init':
                Awaiting::clear();
                DraftStrategy::dispatch($text);

                return 'Réponses reçues. Je rédige la stratégie v1, elle arrive dans quelques instants.';

            case 'mail_address':
                Awaiting::clear();

                // null : pas d'adresse dans le message, il part au Chef.
                return app(ComposeFlow::class)->provideAddress((int) $awaiting['mail'], $text);

            case 'mail_fix':
                Awaiting::clear();

                return app(MailActions::class)->requestRedraft((int) $awaiting['draft'], $text);
        }

        Awaiting::clear();

        return null;
    }

    public function failed(Throwable $e): void
    {
        $this->message->update(['error' => $e->getMessage()]);

        app(Telegram::class)->send(
            "Message #{$this->message->id} bien enregistré, mais son traitement a échoué. Il reste en base, rien n'est perdu.\n"
            .'Erreur : '.Telegram::e(str($e->getMessage())->limit(200))
        );
    }
}
