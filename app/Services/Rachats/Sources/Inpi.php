<?php

namespace App\Services\Rachats\Sources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Registre national des entreprises (INPI), compte gratuit : liste des comptes annuels déposés
 * (exercice, date de dépôt, confidentialité). Identifiants dans .env (INPI_USERNAME, INPI_PASSWORD),
 * jamais journalisés ; sans eux, enabled() est faux et rien n'est appelé.
 */
class Inpi
{
    public function enabled(): bool
    {
        return filled(config('veille_entreprises.inpi.username')) && filled(config('veille_entreprises.inpi.password'));
    }

    /** @return list<array{closing_date: ?string, filed_on: ?string, confidentiality: ?string, type: ?string}> */
    public function filedAccounts(string $siren): array
    {
        $response = Http::withToken($this->token())->timeout(20)->retry(2, 2000, throw: false)
            ->get(config('veille_entreprises.inpi.url')."/companies/{$siren}/attachments");
        $response->throw();

        return collect((array) $response->json('bilans', []))
            ->reject(fn ($b) => (bool) ($b['deleted'] ?? false))
            ->map(fn ($b) => [
                'closing_date' => $b['dateCloture'] ?? null,
                'filed_on' => $b['dateDepot'] ?? null,
                'confidentiality' => $b['confidentiality'] ?? null,
                'type' => $b['typeBilan'] ?? null,
            ])
            ->sortByDesc('closing_date')->values()->all();
    }

    private function token(): string
    {
        return Cache::remember('rachats:inpi:token', now()->addMinutes(30), function () {
            $response = Http::timeout(20)->post(config('veille_entreprises.inpi.url').'/sso/login', [
                'username' => config('veille_entreprises.inpi.username'),
                'password' => config('veille_entreprises.inpi.password'),
            ]);
            $response->throw();

            return (string) $response->json('token');
        });
    }
}
