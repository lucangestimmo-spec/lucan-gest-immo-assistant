<?php

namespace App\Telegram;

use App\Models\InboxMessage;
use App\Models\TelegramFile;
use App\Services\Telegram;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Conservation des documents et photos envoyés au bot :
 * enregistrement à la réception, téléchargement (getFile) sur le disque « local ».
 */
class FileStore
{
    public function __construct(private Telegram $telegram) {}

    /** Enregistre le fichier porté par un message Telegram (ou null s'il n'y en a pas). */
    public function register(InboxMessage $inbox, array $message): ?TelegramFile
    {
        $meta = TelegramFile::metaFromMessage($message);
        if (! $meta) {
            return null;
        }

        return TelegramFile::create($meta + [
            'inbox_message_id' => $inbox->id,
            'telegram_message_id' => $message['message_id'] ?? null,
            'status' => 'en_attente',
        ]);
    }

    /** Télécharge le fichier s'il ne l'est pas déjà. Renvoie true s'il est disponible. */
    public function ensureDownloaded(TelegramFile $file): bool
    {
        if ($file->isDownloaded()) {
            return true;
        }

        try {
            $content = $this->telegram->downloadFile($file->file_id);
            $path = 'telegram/'.now()->format('Y/m').'/'.$file->id.'_'.$file->file_name;
            Storage::disk('local')->put($path, $content);
            $file->update([
                'path' => $path,
                'size' => strlen($content),
                'status' => 'telecharge',
                'error' => null,
            ]);

            return true;
        } catch (Throwable $e) {
            report($e);
            $file->update(['status' => 'erreur', 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return false;
        }
    }
}
