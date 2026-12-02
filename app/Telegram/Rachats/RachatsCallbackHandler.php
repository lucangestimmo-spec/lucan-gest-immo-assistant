<?php

namespace App\Telegram\Rachats;

use App\Models\AcquisitionTarget;
use App\Services\Rachats\Alerts;
use App\Services\Rachats\Decisions;
use App\Services\Rachats\OnDemand;
use App\Services\Rachats\RachatsBot;

/**
 * Clics sur les boutons du bot Lucan Rachats.
 *   r:{cible}:etudier | fouiller | suivre | non | fiche
 *   rf:{siren}   (société choisie pour /fouiller)
 *   rs:{siren}   (société choisie pour /surveiller)
 */
class RachatsCallbackHandler
{
    /** Après ces décisions, les boutons disparaissent ; « Fouiller » et « Voir la fiche » les laissent. */
    private const DECISIONS = ['etudier', 'suivre', 'non'];

    public function __construct(private RachatsBot $bot, private Decisions $decisions, private OnDemand $onDemand, private Alerts $alerts) {}

    public function handle(array $callback): void
    {
        [$type, $key, $action] = array_pad(explode(':', (string) ($callback['data'] ?? '')), 3, '');
        $this->bot->call('answerCallbackQuery', ['callback_query_id' => $callback['id']]);

        if ($type === 'rf' || $type === 'rs') {
            $this->removeButtons($callback);
            $type === 'rf' ? $this->onDemand->startDig($key) : $this->onDemand->addToWatchlist($key);

            return;
        }
        if ($type !== 'r') {
            return;
        }

        $target = AcquisitionTarget::find((int) $key);
        if (! $target) {
            $this->bot->send('Cible introuvable.');

            return;
        }

        // « Fouiller » et « Voir la fiche » envoient leur propre message.
        match ($action) {
            'fouiller' => $this->onDemand->startDig($target->siren, $target),
            'fiche' => $this->bot->send($this->alerts->card($target), RachatsBot::targetButtons($target)),
            default => null,
        };
        if (! in_array($action, self::DECISIONS, true)) {
            return;
        }

        $reply = match ($action) {
            'etudier' => $this->decisions->study($target),
            'suivre' => $this->decisions->follow($target),
            'non' => $this->decisions->dismiss($target),
        };
        $this->removeButtons($callback);
        $this->bot->send($reply);
    }

    private function removeButtons(array $callback): void
    {
        $chatId = (int) ($callback['message']['chat']['id'] ?? 0);
        $messageId = (int) ($callback['message']['message_id'] ?? 0);
        if ($chatId && $messageId) {
            $this->bot->call('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $messageId, 'reply_markup' => ['inline_keyboard' => []]]);
        }
    }
}
