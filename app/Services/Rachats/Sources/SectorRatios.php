<?php

namespace App\Services\Rachats\Sources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Marge d'EBE habituelle d'un secteur (jeu ratios_inpi_bce_sectors, Licence Ouverte) : quartiles 25 %
 * et 75 % de l'EBE rapporté au CA. On prend le niveau NAF le plus précis disponible (5, 4, 3 puis
 * 2 caractères), dans la tranche de CA de l'entreprise si elle existe, sinon toutes tranches.
 */
class SectorRatios
{
    /**
     * @return array{low_pct: float, median_pct: float, high_pct: float, naf_level: string, revenue_band: string, year: string}|null
     */
    public function ebeMargin(?string $naf, ?int $revenue): ?array
    {
        $code = str_replace('.', '', (string) $naf);
        if (! preg_match('/^\d{4}[A-Z]$/', $code)) {
            return null;
        }
        $levels = [$code, substr($code, 0, 4), substr($code, 0, 3), substr($code, 0, 2)];

        $rows = Cache::remember("rachats:ratios-secteur:{$code}", now()->addDays(30), function () use ($levels) {
            $where = implode(' OR ', array_map(fn ($l) => "classe_naf=\"{$l}\"", $levels));
            $response = Http::timeout(20)->retry(2, 2000, throw: false)->get(config('veille_entreprises.fouille.ratios_secteurs_url'), [
                'where' => $where,
                'select' => 'classe_naf,classe_ca,exercice,part_ca_ebe_q25,part_ca_ebe_q50,part_ca_ebe_q75',
                'order_by' => 'exercice desc',
                'limit' => 100,
            ]);
            $response->throw();

            return (array) $response->json('results', []);
        });

        $band = self::revenueBand($revenue);
        foreach ($levels as $level) {
            foreach (array_filter([$band, '*']) as $wanted) {
                $row = collect($rows)->first(fn ($r) => $r['classe_naf'] === $level && $r['classe_ca'] === $wanted
                    && $r['part_ca_ebe_q25'] !== null && $r['part_ca_ebe_q75'] !== null);
                if ($row) {
                    return [
                        'low_pct' => (float) $row['part_ca_ebe_q25'],
                        'median_pct' => (float) $row['part_ca_ebe_q50'],
                        'high_pct' => (float) $row['part_ca_ebe_q75'],
                        'naf_level' => $level,
                        'revenue_band' => $wanted,
                        'year' => (string) $row['exercice'],
                    ];
                }
            }
        }

        return null;
    }

    /** Tranche de CA du jeu de données. */
    public static function revenueBand(?int $revenue): ?string
    {
        return match (true) {
            $revenue === null => null,
            $revenue < 2_000_000 => '<2M',
            $revenue < 10_000_000 => '2M-10M',
            $revenue < 50_000_000 => '10M-50M',
            default => '>50M',
        };
    }
}
