<?php

namespace App\Http\Controllers;

use App\Jobs\DownloadTelegramFile;
use App\Jobs\ProcessInboxMessage;
use App\Models\InboxMessage;
use App\Services\Telegram;
use App\Telegram\CallbackHandler;
use App\Telegram\CommandHandler;
use App\Telegram\FileStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Point d'entrée Telegram. Répond toujours vite (200) ; le travail lourd part en file d'attente.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, Telegram $telegram, CommandHandler $commands, CallbackHandler $callbacks, FileStore $files): JsonResponse
    {
        $secret = (string) config('assistant.telegram.webhook_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(403);
        }

        $ownerId = (int) config('assistant.telegram.owner_id');
        $update = $request->all();

        // Clic sur un bouton.
        if (isset($update['callback_query'])) {
            if ((int) ($update['callback_query']['from']['id'] ?? 0) === $ownerId) {
                $callbacks->handle($update['callback_query']);
            }

            return $this->ok();
        }

        $message = $update['message'] ?? $update['edited_message'] ?? null;
        if (! $message || (int) ($message['from']['id'] ?? 0) !== $ownerId) {
            return $this->ok(); // Tout autre expéditeur est ignoré en silence.
        }

        $type = match (true) {
            isset($message['text']) => 'text',
            isset($message['photo']) => 'photo',
            isset($message['document']) => 'document',
            isset($message['voice']) => 'voice',
            default => 'other',
        };

        // Rien ne se perd : enregistrement brut avant tout traitement.
        $inbox = InboxMessage::create([
            'telegram_message_id' => $message['message_id'] ?? null,
            'type' => $type,
            'content' => $message['text'] ?? $message['caption'] ?? null,
            'raw' => $message,
        ]);

        if ($type === 'voice') {
            $telegram->send("Vocal enregistré (#{$inbox->id}), mais je ne lis que le texte. Utilise le micro du clavier (dictée Apple) plutôt que l'enregistrement vocal Telegram.");
            $inbox->update(['routed_to' => 'voice', 'processed_at' => now()]);

            return $this->ok();
        }

        // Document ou photo : conservé (getFile) pour pouvoir être joint à un mail.
        if (in_array($type, ['photo', 'document'], true) && isset($update['message'])) {
            $file = $files->register($inbox, $message);
            if ($file) {
                $hasCaption = trim((string) $inbox->content) !== '';
                DownloadTelegramFile::dispatch($file, ! $hasCaption);
                if (! $hasCaption) {
                    return $this->ok(); // Le job confirme la réception (nom + taille).
                }
            }
        }

        $text = (string) $inbox->content;
        if (str_starts_with($text, '/')) {
            $reply = $commands->handle($text);
            if ($reply !== null) {
                $inbox->update(['routed_to' => 'command', 'reply' => strip_tags($reply), 'processed_at' => now()]);

                return $this->ok();
            }
        }

        ProcessInboxMessage::dispatch($inbox);

        return $this->ok();
    }

    private function ok(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }
}
