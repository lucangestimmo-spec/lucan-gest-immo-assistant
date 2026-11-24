<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client minimal de la Telegram Bot API (sans dépendance).
 * Les messages partent en HTML : tout texte venant de l'utilisateur ou du modèle passe par e().
 */
class Telegram
{
    private const MAX_LENGTH = 4000;

    public function send(string $html, ?array $buttons = null, ?int $chatId = null): ?array
    {
        $chatId ??= (int) config('assistant.telegram.owner_id');
        $chunks = $this->split($html);
        $last = null;

        foreach ($chunks as $i => $chunk) {
            $payload = [
                'chat_id' => $chatId,
                'text' => $chunk,
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
            ];
            // Les boutons vont sous le dernier morceau.
            if ($buttons && $i === array_key_last($chunks)) {
                $payload['reply_markup'] = ['inline_keyboard' => $buttons];
            }
            $last = $this->call('sendMessage', $payload);
        }

        return $last;
    }

    public function answerCallback(string $callbackId, string $text = ''): void
    {
        $this->call('answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackId,
            'text' => $text ?: null,
        ]));
    }

    public function removeButtons(int $chatId, int $messageId): void
    {
        $this->call('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => []],
        ]);
    }

    public function setWebhook(string $url, string $secret): mixed
    {
        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'edited_message', 'callback_query'],
            'drop_pending_updates' => true,
        ]);
    }

    public function call(string $method, array $payload): mixed
    {
        $token = config('assistant.telegram.token');
        $response = Http::timeout(15)->post("https://api.telegram.org/bot{$token}/{$method}", $payload);

        if (! $response->successful()) {
            Log::warning("Telegram {$method} a échoué", ['status' => $response->status(), 'body' => $response->body()]);

            return null;
        }

        return $response->json('result');
    }

    /** Boutons standard sous une relance de tâche. */
    public static function taskButtons(Task $task): array
    {
        return [
            [
                ['text' => 'Fait', 'callback_data' => "t:{$task->id}:done"],
                ['text' => 'Abandonner', 'callback_data' => "t:{$task->id}:drop"],
            ],
            [
                ['text' => '+1 h', 'callback_data' => "t:{$task->id}:p1h"],
                ['text' => 'Demain', 'callback_data' => "t:{$task->id}:ptom"],
                ['text' => 'Autre date', 'callback_data' => "t:{$task->id}:pdate"],
            ],
        ];
    }

    public static function e(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function split(string $text): array
    {
        if (mb_strlen($text) <= self::MAX_LENGTH) {
            return [$text];
        }

        $chunks = [];
        $current = '';
        foreach (explode("\n", $text) as $line) {
            if (mb_strlen($current) + mb_strlen($line) + 1 > self::MAX_LENGTH && $current !== '') {
                $chunks[] = $current;
                $current = '';
            }
            $current .= ($current === '' ? '' : "\n").$line;
        }
        $chunks[] = $current;

        return $chunks;
    }
}
