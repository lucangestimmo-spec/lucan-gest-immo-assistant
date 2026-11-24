<?php

namespace App\Jobs;

use App\Mailbox\ComposeFlow;
use App\Models\MailMessage;
use App\Services\Telegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Suite de la préparation d'un nouveau mail après un clic (contact ou fichier choisi). */
class ContinueCompose implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 240;

    public function __construct(public MailMessage $mail) {}

    public function handle(ComposeFlow $flow): void
    {
        $this->mail->refresh();
        if ($this->mail->status !== 'preparation') {
            return;
        }
        $flow->advance($this->mail);
    }

    public function failed(Throwable $e): void
    {
        app(Telegram::class)->send('La préparation du mail #'.$this->mail->id.' a échoué : '.Telegram::e(str($e->getMessage())->limit(200)).'. Rien n\'a été envoyé.');
    }
}
