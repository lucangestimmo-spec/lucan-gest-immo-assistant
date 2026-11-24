<?php

namespace App\Mailbox;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Recherche dans les contacts Google (People API), en lecture seule.
 * Inactive tant que services.google_contacts.enabled est faux : find() renvoie alors [].
 */
class GoogleContacts
{
    public function enabled(): bool
    {
        $c = (array) config('services.google_contacts');

        return ! empty($c['enabled']) && ! empty($c['client_id']) && ! empty($c['client_secret'])
            && array_filter((array) ($c['refresh_tokens'] ?? [])) !== [];
    }

    /**
     * @return list<array{email: string, name: string, box: string}>
     */
    public function find(string $query): array
    {
        if (! $this->enabled() || trim($query) === '') {
            return [];
        }

        $found = [];
        foreach (array_filter((array) config('services.google_contacts.refresh_tokens')) as $box => $refreshToken) {
            try {
                $token = $this->accessToken((string) $box, (string) $refreshToken);
                foreach (['people:searchContacts', 'otherContacts:search'] as $endpoint) {
                    $response = Http::withToken($token)->timeout(10)->get("https://people.googleapis.com/v1/{$endpoint}", [
                        'query' => $query,
                        'readMask' => 'names,emailAddresses',
                        'pageSize' => 20,
                    ]);
                    foreach ((array) $response->json('results', []) as $result) {
                        $person = $result['person'] ?? [];
                        $name = (string) ($person['names'][0]['displayName'] ?? '');
                        foreach ((array) ($person['emailAddresses'] ?? []) as $e) {
                            if (! empty($e['value'])) {
                                $found[] = ['email' => strtolower($e['value']), 'name' => $name, 'box' => (string) $box];
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                // Une boîte injoignable ne bloque pas la recherche.
                report($e);
            }
        }

        return $found;
    }

    private function accessToken(string $box, string $refreshToken): string
    {
        return Cache::remember("google_contacts:token:{$box}", 3000, function () use ($refreshToken) {
            $response = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('services.google_contacts.client_id'),
                'client_secret' => config('services.google_contacts.client_secret'),
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ])->throw();

            return (string) $response->json('access_token');
        });
    }
}
