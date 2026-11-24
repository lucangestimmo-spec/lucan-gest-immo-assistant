<?php

namespace App\Jobs;

use App\Mailbox\ComposeFlow;
use App\Models\TelegramFile;
use App\Services\Telegram;
use App\Telegram\FileStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Télécharge un document ou une photo reçu sur Telegram.
 * Sans légende, le bot confirme la réception (nom + taille) et, si un mail attend
 * une pièce jointe, propose de l'y joindre. Avec légende, le Chef traite la demande ensuite.
 */
class DownloadTelegramFile implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60];

    public int $timeout = 180;

    public function __construct(public TelegramFile $file, public bool $notify = true) {}

    public function handle(FileStore $store, Telegram $telegram, ComposeFlow $flow): void
    {
        $ok = $store->ensureDownloaded($this->file);
        $this->file->refresh();

        if (! $ok) {
            $telegram->send('📎 Je n\'ai pas pu récupérer « '.Telegram::e($this->file->file_name).' » : '
                .Telegram::e(str((string) $this->file->error)->limit(200))."\nIl ne pourra pas être joint à un mail.");

            return;
        }

        if (! $this->notify) {
            return;
        }

        $this->file->inboxMessage?->update([
            'routed_to' => 'fichier',
            'reply' => 'Fichier reçu et conservé : '.$this->file->label(),
            'processed_at' => now(),
        ]);

        $buttons = $flow->buttonsForWaitingMails($this->file);
        $sent = $telegram->send(
            '📎 Fichier reçu et conservé : '.Telegram::e($this->file->label())."\n"
            .($buttons
                ? 'Un mail attend une pièce jointe : touche le bouton pour l\'y joindre.'
                : 'Dis-moi à qui l\'envoyer (« envoie ça à … »), ou réponds à ce message.'),
            $buttons ?: null,
        );
        if (isset($sent['message_id'])) {
            $this->file->update(['notice_message_id' => $sent['message_id']]);
        }
    }
}
