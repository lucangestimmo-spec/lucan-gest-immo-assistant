<?php

namespace App\Jobs;

use App\Agents\MailAgent;
use App\Mailbox\MailActions;
use App\Models\MailDraft;
use App\Services\Telegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RedraftMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public MailDraft $draft, public string $instruction) {}

    public function handle(MailAgent $agent, MailActions $actions): void
    {
        $this->draft->load('mail');
        if (! $this->draft->isSendable()) {
            return;
        }

        $agent->draft($this->draft->mail, $this->draft, $this->instruction);
        $actions->present($this->draft->mail);
    }

    public function failed(Throwable $e): void
    {
        app(Telegram::class)->send('La correction de la réponse a échoué : '.Telegram::e(str($e->getMessage())->limit(200)).' — réessaie avec /mail '.$this->draft->mail_message_id.'.');
    }
}
