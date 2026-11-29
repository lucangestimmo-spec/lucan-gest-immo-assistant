<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Client de Lucan Finance (même VPS) pour le brief du matin : GET /api/v1/brief, un appel par
 * jeton reports:read (organisation pro ou Foyer). Délai de 10 s, une seule nouvelle tentative.
 */
class LucanFinance
{
    /** Organisations dont le jeton est renseigné, dans l'ordre pro puis Foyer. */
    public function organizations(): array
    {
        return array_keys(array_filter((array) config('assistant.lucan_finance.tokens')));
    }

    /**
     * @return array{organisation: array, echeances: array, obligations: array, tresorerie: array, a_traiter: array, sauvegarde: ?array}
     *
     * @throws RuntimeException jeton absent, Lucan Finance injoignable ou réponse inattendue
     */
    public function brief(string $organization): array
    {
        $token = config("assistant.lucan_finance.tokens.{$organization}");
        if (! $token) {
            throw new RuntimeException("jeton {$organization} absent");
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout((int) config('assistant.lucan_finance.timeout', 10))
            ->retry(2, 1000, fn ($e) => $e instanceof ConnectionException || ($e->response?->serverError() ?? false), throw: false)
            ->get(rtrim((string) config('assistant.lucan_finance.url'), '/').'/brief', [
                'prets_jours' => (int) config('assistant.brief.payments_days', 7),
                'obligations_jours' => (int) config('assistant.brief.obligations_days', 30),
            ]);

        if (! $response->successful()) {
            throw new RuntimeException("HTTP {$response->status()}");
        }
        $json = $response->json();
        if (! is_array($json) || ! isset($json['tresorerie'], $json['echeances'], $json['obligations'], $json['a_traiter'])) {
            throw new RuntimeException('réponse inattendue');
        }

        return $json;
    }
}
