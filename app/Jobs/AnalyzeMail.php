<?php

namespace App\Jobs;

use App\Agents\MailAgent;
use App\Mailbox\MailActions;
use App\Models\MailMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class AnalyzeMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public MailMessage $mail) {}

    public function handle(MailAgent $agent, MailActions $actions): void
    {
        // Relance du job après une erreur : l'analyse est faite, il reste à présenter.
        if (in_array($this->mail->status, ['analyse', 'propose'], true)) {
            $actions->present($this->mail);

            return;
        }
        if ($this->mail->status !== 'nouveau') {
            return;
        }

        if ($agent->analyze($this->mail)) {
            $actions->present($this->mail);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->mail->update(['status' => 'erreur', 'error' => $e->getMessage()]);
    }
}
