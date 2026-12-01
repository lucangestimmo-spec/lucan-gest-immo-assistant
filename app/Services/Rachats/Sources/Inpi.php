<?php

namespace App\Services\Rachats\Sources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Registre national des entreprises (INPI), compte gratuit : liste des comptes annuels déposés
 * (exercice, date de dépôt, confidentialité). Identifiants dans .env (INPI_USERNAME, INPI_PASSWORD),
 * jamais journalisés ; sans eux, enabled() est faux et rien n'est appelé. Un compte sans accès API
 * (refus 403 connection_type_not_allowed) coupe l'INPI jusqu'au lendemain, avec une seule ligne au journal.
 */
class Inpi
{
    public const CUT_KEY = 'rachats:inpi:coupe';

    public function enabled(): bool
    {
        return filled(config('veille_entreprises.inpi.username')) && filled(config('veille_entreprises.inpi.password'))
            && ! Cache::has(self::CUT_KEY);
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

    /**
     * Dernier bilan saisi public : dettes financières (DS+DT+DU+DV), trésorerie (disponibilités CF−CG et
     * valeurs mobilières de placement CD−CE) et dette nette. Codes de la liasse 2050-2051, colonne m1 (exercice N),
     * ceux des formules publiées avec le jeu ratios_inpi_bce. Null sans bilan public lisible.
     *
     * @return array{closing_date: ?string, financial_debt: int, cash: int, net_debt: int}|null
     */
    public function balanceSheet(string $siren): ?array
    {
        $response = Http::withToken($this->token())->timeout(20)->retry(2, 2000, throw: false)
            ->get(config('veille_entreprises.inpi.url')."/companies/{$siren}/attachments");
        $response->throw();

        $latest = collect((array) $response->json('bilansSaisis', []))
            ->reject(fn ($b) => (bool) ($b['deleted'] ?? false) || ($b['confidentiality'] ?? '') !== 'Public')
            ->sortByDesc(fn ($b) => $b['bilanSaisi']['bilan']['identite']['dateClotureExercice'] ?? '')
            ->first();
        if (! $latest) {
            return null;
        }

        $codes = [];
        foreach ((array) ($latest['bilanSaisi']['bilan']['detail']['pages'] ?? []) as $page) {
            foreach ((array) ($page['liasses'] ?? []) as $cell) {
                $codes[$cell['code'] ?? ''] = (int) ($cell['m1'] ?? 0);
            }
        }
        if (! isset($codes['DU']) && ! isset($codes['CF'])) {
            return null; // bilan simplifié ou incomplet : codes différents
        }
        $v = fn (string $code) => $codes[$code] ?? 0;
        $debt = $v('DS') + $v('DT') + $v('DU') + $v('DV');
        $cash = $v('CF') - $v('CG') + $v('CD') - $v('CE');

        return [
            'closing_date' => trim((string) ($latest['bilanSaisi']['bilan']['identite']['dateClotureExercice'] ?? '')) ?: null,
            'financial_debt' => $debt,
            'cash' => $cash,
            'net_debt' => $debt - $cash,
        ];
    }

    private function token(): string
    {
        return Cache::remember('rachats:inpi:token', now()->addMinutes(30), function () {
            $response = Http::timeout(20)->post(config('veille_entreprises.inpi.url').'/sso/login', [
                'username' => config('veille_entreprises.inpi.username'),
                'password' => config('veille_entreprises.inpi.password'),
            ]);
            if ($response->status() === 403 && $response->json('errorCode') === 'connection_type_not_allowed') {
                Cache::put(self::CUT_KEY, true, now()->addDay()->startOfDay());
                Log::warning('INPI : le compte n\'a pas l\'accès API (403 connection_type_not_allowed), INPI coupé jusqu\'à demain.');

                throw new RuntimeException(self::CUT_KEY);
            }
            $response->throw();

            return (string) $response->json('token');
        });
    }
}
