<?php

namespace App\Jobs;

use App\Agents\MailAgent;
use App\Mailbox\MailActions;
use App\Models\MailMessage;
use App\Services\Telegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Rédaction demandée par Guillaume (bouton « Rédiger une réponse »). */
class DraftMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public MailMessage $mail) {}

    public function handle(MailAgent $agent, MailActions $actions): void
    {
        $this->mail->refresh();
        if (! in_array($this->mail->status, ['analyse', 'vu', 'silencieux'], true)) {
            return;
        }

        $this->mail->update([
            'needs_reply' => true,
            'reply_channel' => $agent->isNoReply($this->mail) ? 'texte_a_copier' : 'email',
        ]);
        $agent->draft($this->mail);
        $actions->present($this->mail);
    }

    public function failed(Throwable $e): void
    {
        app(Telegram::class)->send('La rédaction de la réponse a échoué : '.Telegram::e(str($e->getMessage())->limit(200)).' — réessaie avec /mail '.$this->mail->id.'.');
    }
}
