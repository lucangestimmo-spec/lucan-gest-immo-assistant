<?php

namespace App\Services\Rachats\Sources;

use App\Services\Rachats\Classifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * API Recherche d'entreprises (recherche-entreprises.api.gouv.fr), gratuite et sans clé.
 * Fiche gardée en cache quelques jours : la même entreprise revient souvent au BODACC.
 */
class RechercheEntreprises
{
    /**
     * @return array{siren: string, name: string, naf: ?string, department: ?string, postal_code: ?string, city: ?string, headcount_band: ?string, created_on: ?string, revenue: ?int, net_income: ?int, finances_year: ?string, oldest_manager_birth_year: ?int, active: bool, address: ?string, legal_form: ?string, managers: list<array{name: string, birth_year: ?int, role: ?string}>}|null
     */
    public function company(string $siren): ?array
    {
        $days = (int) config('veille_entreprises.sources.recherche_entreprises.cache_jours');

        return Cache::remember("rachats:entreprise:{$siren}", now()->addDays($days), function () use ($siren) {
            Sleep::usleep(1000 * (int) config('veille_entreprises.sources.recherche_entreprises.pause_ms'));
            $response = Http::timeout(15)
                ->retry(3, 2000, fn ($e) => $e instanceof ConnectionException
                    || in_array(optional($e->response ?? null)->status(), [429, 500, 502, 503, 504], true), throw: false)
                ->get(config('veille_entreprises.sources.recherche_entreprises.url').'/search', ['q' => $siren, 'per_page' => 1]);
            $response->throw();

            $result = collect($response->json('results', []))->firstWhere('siren', $siren);

            return $result ? self::normalize($result) : null;
        });
    }

    /** @return array<string, mixed> */
    public static function normalize(array $r): array
    {
        $siege = (array) ($r['siege'] ?? []);
        $finances = (array) ($r['finances'] ?? []);
        krsort($finances);
        $year = array_key_first($finances);
        $revenue = $year !== null ? ($finances[$year]['ca'] ?? null) : null;

        $births = array_filter(array_map(
            fn ($d) => isset($d['annee_de_naissance']) ? (int) $d['annee_de_naissance'] : null,
            (array) ($r['dirigeants'] ?? []),
        ));

        return [
            'siren' => (string) $r['siren'],
            'name' => (string) ($r['nom_complet'] ?? $r['nom_raison_sociale'] ?? $r['siren']),
            'naf' => Classifier::normalizeNaf($r['activite_principale'] ?? null),
            'department' => $siege['departement'] ?? null,
            'postal_code' => $siege['code_postal'] ?? null,
            'city' => $siege['libelle_commune'] ?? null,
            'headcount_band' => $r['tranche_effectif_salarie'] ?? null,
            'created_on' => $r['date_creation'] ?? null,
            // Un CA à 0 signifie un compte de résultat confidentiel : inconnu.
            'revenue' => $revenue ? (int) $revenue : null,
            'net_income' => $year !== null && isset($finances[$year]['resultat_net']) ? (int) $finances[$year]['resultat_net'] : null,
            'finances_year' => $year !== null ? (string) $year : null,
            'oldest_manager_birth_year' => $births ? min($births) : null,
            'address' => $siege['adresse'] ?? null,
            'legal_form' => $r['nature_juridique'] ?? null,
            // Dirigeants tels que publiés au registre (nom, année de naissance, qualité) ; commissaires aux comptes exclus.
            'managers' => array_values(array_map(fn ($d) => [
                'name' => trim(($d['prenoms'] ?? '').' '.($d['nom'] ?? $d['denomination'] ?? '')),
                'birth_year' => isset($d['annee_de_naissance']) ? (int) $d['annee_de_naissance'] : null,
                'role' => $d['qualite'] ?? null,
            ], array_filter((array) ($r['dirigeants'] ?? []), fn ($d) => ! str_contains((string) ($d['qualite'] ?? ''), 'ommissaire')))),
            'active' => ($r['etat_administratif'] ?? 'A') === 'A',
        ];
    }
}
