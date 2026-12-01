<?php

namespace App\Services\Rachats;

/**
 * Critères de l'étape 1 (config/veille_entreprises.php) appliqués sans IA : secteur, zone,
 * exclusions et taille minimale d'une entreprise.
 */
class Classifier
{
    /** Secteur d'un code NAF (« 10.39B » ou « 1039B ») : agroalimentaire, loisirs, autre ; null si exclu. */
    public function sector(?string $naf): ?string
    {
        $naf = self::normalizeNaf($naf);
        if ($naf !== null && in_array($naf, (array) config('veille_entreprises.naf_exclus'), true)) {
            return null;
        }

        foreach ((array) config('veille_entreprises.secteurs') as $key => $sector) {
            if ($naf !== null && in_array($naf, (array) $sector['naf'], true)) {
                return $key;
            }
        }

        return 'autre';
    }

    /** prioritaire, secondaire, hors_zone ; null si le département est inconnu. */
    public function zone(?string $department): ?string
    {
        if ($department === null || $department === '') {
            return null;
        }

        return match (true) {
            in_array($department, (array) config('veille_entreprises.zones.prioritaires'), true) => 'prioritaire',
            in_array($department, (array) config('veille_entreprises.zones.secondaires'), true) => 'secondaire',
            default => 'hors_zone',
        };
    }

    /** Une cible hors zone n'est gardée que dans les secteurs où une marque se reprend de loin. */
    public function keepsZone(?string $sector, ?string $zone): bool
    {
        return $zone !== 'hors_zone' || in_array($sector, (array) config('veille_entreprises.secteurs_hors_zone'), true);
    }

    /**
     * Assez grosse pour viser un EBE de 200 k€ : tranche d'effectif ou dernier CA publié.
     * Effectif inconnu (NN) et CA confidentiel ou absent : non.
     */
    public function isBigEnough(?string $headcountBand, ?int $revenue): bool
    {
        $min = (array) config('veille_entreprises.taille_min');
        $band = (string) $headcountBand;

        return (ctype_digit($band) && $band >= (string) $min['tranche_effectif'])
            || ($revenue !== null && $revenue >= (int) $min['ca']);
    }

    /** Ni effectif connu (NN ou absent) ni CA publié. */
    public function isSizeUnknown(?string $headcountBand, ?int $revenue): bool
    {
        return ! ctype_digit((string) $headcountBand) && $revenue === null;
    }

    public static function normalizeNaf(?string $naf): ?string
    {
        $naf = strtoupper(str_replace(['.', ' '], '', (string) $naf));
        if (! preg_match('/^\d{4}[A-Z]$/', $naf)) {
            return null;
        }

        return substr($naf, 0, 2).'.'.substr($naf, 2);
    }
}
