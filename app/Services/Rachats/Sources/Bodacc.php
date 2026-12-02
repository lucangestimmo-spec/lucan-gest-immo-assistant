<?php

namespace App\Services\Rachats\Sources;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * BODACC en open data (OpenDataSoft, Licence Ouverte), sans clé. Export JSON : pas de limite
 * de 100 lignes. Les champs listepersonnes, jugement, acte… sont du JSON stocké en texte.
 */
class Bodacc
{
    /**
     * Procédures collectives et homologations de conciliation de personnes morales publiées depuis cette
     * date, jugements retenus seulement (isRetained).
     *
     * @param  list<string>  $departments  vide : toute la France
     * @return list<array<string, mixed>>
     */
    public function collectiveProceedings(Carbon $since, array $departments = []): array
    {
        $where = "(familleavis=\"collective\" OR familleavis=\"conciliation\") AND dateparution>=date'{$since->toDateString()}'";
        if ($departments !== []) {
            $where .= ' AND ('.implode(' OR ', array_map(fn ($d) => "numerodepartement=\"{$d}\"", $departments)).')';
        }

        return array_values(array_filter(
            array_map(self::normalize(...), $this->export($where)),
            fn ($a) => $a['siren'] !== null && $a['person_type'] === 'pm' && self::isRetained($a),
        ));
    }

    /** Modification de la direction (dirigeant, président, gérant, administration). */
    public static function isManagementChange(array $notice): bool
    {
        return $notice['family'] === 'modification'
            && preg_match('/administration|dirigeant|pr[ée]sident|g[ée]rant|directeur g[ée]n[ée]ral/iu', (string) ($notice['change'] ?? '')) === 1;
    }

    /** Jugement utile : ouverture, conversion, résolution, plan de cession ; ou homologation d'une conciliation. */
    public static function isRetained(array $notice): bool
    {
        $natures = match ($notice['family']) {
            'collective' => config('veille_entreprises.sources.bodacc.natures'),
            'conciliation' => config('veille_entreprises.sources.bodacc.natures_conciliation'),
            default => null,
        };

        return $natures !== null && preg_match((string) $natures, (string) $notice['judgment']) === 1
            && preg_match((string) config('veille_entreprises.sources.bodacc.natures_exclues'), (string) $notice['judgment']) !== 1;
    }

    /**
     * Toute publication (procédure, vente, dépôt des comptes, modification…) sur ces SIREN depuis cette date.
     *
     * @param  list<string>  $sirens
     * @return list<array<string, mixed>>
     */
    public function publicationsFor(array $sirens, Carbon $since): array
    {
        if ($sirens === []) {
            return [];
        }
        $registers = implode(' OR ', array_map(fn ($s) => "registre=\"{$s}\"", $sirens));

        return array_map(self::normalize(...), $this->export("({$registers}) AND dateparution>=date'{$since->toDateString()}'"));
    }

    /** @return list<array<string, mixed>> */
    private function export(string $where): array
    {
        $response = Http::timeout(60)->retry(2, 3000, throw: false)
            ->get(config('veille_entreprises.sources.bodacc.url').'/exports/json', [
                'where' => $where,
                'order_by' => 'dateparution',
            ]);
        $response->throw();

        return (array) $response->json();
    }

    /** @return array<string, mixed> */
    public static function normalize(array $r): array
    {
        $person = (array) (json_decode((string) ($r['listepersonnes'] ?? ''), true)['personne'] ?? []);
        if (array_is_list($person)) {
            $person = (array) ($person[0] ?? []);
        }
        $judgment = (array) json_decode((string) ($r['jugement'] ?? ''), true);
        $filing = (array) json_decode((string) ($r['depot'] ?? ''), true);
        $change = (array) json_decode((string) ($r['modificationsgenerales'] ?? ''), true);
        $registers = (array) ($r['registre'] ?? []);
        $siren = collect($registers)->map(fn ($v) => str_replace(' ', '', (string) $v))->first(fn ($v) => preg_match('/^\d{9}$/', $v) === 1);

        return [
            'id' => (string) $r['id'],
            'siren' => $siren,
            'family' => (string) ($r['familleavis'] ?? ''),
            'family_label' => (string) ($r['familleavis_lib'] ?? ''),
            'published_at' => (string) ($r['dateparution'] ?? ''),
            'department' => $r['numerodepartement'] ?? null,
            'court' => $r['tribunal'] ?? null,
            'name' => (string) ($r['commercant'] ?? $person['denomination'] ?? ''),
            'person_type' => $person['typePersonne'] ?? null,
            'activity' => $person['activite'] ?? null,
            'judgment' => $judgment['nature'] ?? null,
            'judgment_date' => $judgment['date'] ?? null,
            'judgment_text' => $judgment['complementJugement'] ?? null,
            'url' => $r['url_complete'] ?? null,
            // Dépôt des comptes : date de clôture de l'exercice déposé.
            'accounts_closing' => $filing['dateCloture'] ?? null,
            // Modification : ce qui change, et la direction publiée avec l'annonce.
            'change' => $change['descriptif'] ?? null,
            'management' => $person['administration'] ?? null,
        ];
    }
}
