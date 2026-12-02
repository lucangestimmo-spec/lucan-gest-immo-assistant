<?php

namespace App\Http\Controllers;

use App\Services\Rachats\Decisions;
use App\Services\Rachats\RachatsBot;
use App\Telegram\Rachats\RachatsCallbackHandler;
use App\Telegram\Rachats\RachatsCommandHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Webhook du bot « Lucan Rachats » : son propre secret, Guillaume seul. Le webhook de l'assistant
 * (/telegram/webhook) n'est pas concerné.
 */
class RachatsWebhookController extends Controller
{
    public function __invoke(Request $request, RachatsBot $bot, RachatsCommandHandler $commands, RachatsCallbackHandler $callbacks, Decisions $decisions): JsonResponse
    {
        if (! $bot->configured() || ! hash_equals($bot->webhookSecret(), (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(403);
        }
        $update = $request->all();

        if (isset($update['callback_query'])) {
            if ($bot->allows((int) ($update['callback_query']['from']['id'] ?? 0))) {
                $callbacks->handle($update['callback_query']);
            }

            return response()->json(['ok' => true]);
        }

        $message = $update['message'] ?? null;
        $text = trim((string) ($message['text'] ?? ''));
        if (! $message || ! $bot->allows((int) ($message['from']['id'] ?? 0)) || $text === '') {
            return response()->json(['ok' => true]); // Tout autre expéditeur est ignoré en silence.
        }

        if (str_starts_with($text, '/')) {
            $commands->handle($text);
        } else {
            // Raison d'un « Pas intéressé », sinon rappel des commandes (ce bot ne converse pas : c'est le rôle du Chef).
            $bot->send($decisions->reason($text) ?? $commands->help());
        }

        return response()->json(['ok' => true]);
    }
}
