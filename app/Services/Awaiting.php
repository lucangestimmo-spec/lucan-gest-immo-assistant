<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Mémorise une question en attente de réponse (date de report, raison d'abandon, entretien stratégie).
 * Le prochain message texte y répond au lieu de partir vers le Chef.
 */
class Awaiting
{
    private const KEY = 'assistant:awaiting';

    public static function set(string $kind, array $data = [], int $minutes = 30): void
    {
        Cache::put(self::KEY, ['kind' => $kind] + $data, now()->addMinutes($minutes));
    }

    public static function get(): ?array
    {
        return Cache::get(self::KEY);
    }

    public static function clear(): void
    {
        Cache::forget(self::KEY);
    }
}
