<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;
use App\Services\Telegram;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bot Telegram « Lucan Rachats » (étape 6) : même couche Telegram que l'assistant, autre jeton, Guillaume seul.
 * Chaque envoi attend la fin de la transaction en cours : une simulation (annulée) n'envoie donc rien.
 * Le jeton n'apparaît jamais dans le journal.
 */
class RachatsBot
{
    public function __construct(private Telegram $telegram) {}

    public function configured(): bool
    {
        return filled(config('veille_entreprises.telegram.token')) && $this->ownerId() > 0;
    }

    public function allows(int $userId): bool
    {
        return in_array($userId, (array) config('veille_entreprises.telegram.allowed_user_ids'), true);
    }

    /** Secret du webhook, dérivé de APP_KEY (rien de plus à mettre dans le .env). */
    public function webhookSecret(): string
    {
        return hash_hmac('sha256', 'lucan-rachats-webhook', (string) config('app.key'));
    }

    /** Envoi à Guillaume, après validation de la transaction en cours (rien si elle est annulée). */
    public function send(string $html, ?array $buttons = null): void
    {
        if (! $this->configured()) {
            return;
        }
        DB::afterCommit(fn () => $this->safely(fn (Telegram $bot) => $bot->send($html, $buttons)));
    }

    /** Appel direct de la Bot API (réponse à un clic, retrait des boutons, webhook, menu). */
    public function call(string $method, array $payload): mixed
    {
        return $this->configured() ? $this->safely(fn (Telegram $bot) => $bot->call($method, $payload)) : null;
    }

    /** Le message d'erreur d'une connexion contient l'URL, donc le jeton : il est masqué avant d'être journalisé. */
    private function safely(callable $request): mixed
    {
        try {
            return $request($this->telegram->forBot((string) config('veille_entreprises.telegram.token'), $this->ownerId()));
        } catch (Throwable $e) {
            Log::warning('Lucan Rachats : appel Telegram impossible', ['erreur' => str_replace((string) config('veille_entreprises.telegram.token'), '***', $e->getMessage())]);

            return null;
        }
    }

    /** Boutons sous une cible. */
    public static function targetButtons(AcquisitionTarget $target): array
    {
        return [
            [
                ['text' => 'Étudier', 'callback_data' => "r:{$target->id}:etudier"],
                ['text' => 'Fouiller', 'callback_data' => "r:{$target->id}:fouiller"],
                ['text' => 'Suivre', 'callback_data' => "r:{$target->id}:suivre"],
            ],
            [
                ['text' => 'Pas intéressé', 'callback_data' => "r:{$target->id}:non"],
                ['text' => 'Voir la fiche', 'callback_data' => "r:{$target->id}:fiche"],
            ],
        ];
    }

    /** Un bouton « fiche » par cible (résumés et /rachats). */
    public static function cardButtons(iterable $targets): array
    {
        $rows = [];
        foreach ($targets as $target) {
            $rows[] = [['text' => "#{$target->id} ".str($target->name)->limit(30), 'callback_data' => "r:{$target->id}:fiche"]];
        }

        return $rows;
    }

    private function ownerId(): int
    {
        return (int) (config('veille_entreprises.telegram.allowed_user_ids')[0] ?? 0);
    }
}
