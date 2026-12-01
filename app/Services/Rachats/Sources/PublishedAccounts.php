<?php

namespace App\Services\Rachats\Sources;

use Illuminate\Support\Facades\Http;

/**
 * Comptes publiés (jeu ratios_inpi_bce de data.economie.gouv.fr, Licence Ouverte) : un exercice
 * par ligne avec CA, EBE, résultat net et ratios. Compte de résultat confidentiel : CA et EBE à 0, lus comme inconnus.
 */
class PublishedAccounts
{
    /**
     * Dettes financières d'un exercice, hors concours bancaires courants : capacité de remboursement
     * (DS+DT+DU+DV−EH, divisé par la CAF) × CAF (caf_sur_ca × CA). Null sans CA public ou si la CAF est négative.
     */
    public static function financialDebt(array $exercise): ?int
    {
        if ($exercise['revenue'] === null || $exercise['caf_margin'] === null || $exercise['repayment_capacity'] === null) {
            return null;
        }
        $caf = $exercise['caf_margin'] / 100 * $exercise['revenue'];

        return $caf > 0 ? max(0, (int) round($exercise['repayment_capacity'] * $caf)) : null;
    }

    /** @return list<array{year: string, closing_date: string, revenue: ?int, ebe: ?int, net_income: ?int, ebe_margin: ?float, debt_ratio: ?float, equity_ratio: ?float, liquidity_ratio: ?float, caf_margin: ?float, repayment_capacity: ?float, confidentiality: ?string}> */
    public function forSiren(string $siren, ?int $years = null): array
    {
        $response = Http::timeout(20)->retry(2, 2000, throw: false)->get(config('veille_entreprises.enrichissement.ratios_url'), [
            'where' => "siren=\"{$siren}\"",
            'order_by' => 'date_cloture_exercice desc',
            'limit' => $years ?? (int) config('veille_entreprises.enrichissement.exercices'),
        ]);
        $response->throw();

        return array_map(function (array $r) {
            $confidential = str_contains(strtolower((string) ($r['confidentiality'] ?? '')), 'confidentiel');
            $known = fn ($v) => $v === null || ($confidential && (int) $v === 0) ? null : (int) $v;

            return [
                'year' => substr((string) $r['date_cloture_exercice'], 0, 4),
                'closing_date' => (string) $r['date_cloture_exercice'],
                'revenue' => $known($r['chiffre_d_affaires'] ?? null),
                'ebe' => $known($r['ebe'] ?? null),
                'net_income' => isset($r['resultat_net']) ? (int) $r['resultat_net'] : null,
                'ebe_margin' => $confidential ? null : ($r['marge_ebe'] ?? null),
                'debt_ratio' => $r['taux_d_endettement'] ?? null,
                // Ratios du bilan, publiés même quand le compte de résultat est confidentiel.
                'equity_ratio' => $r['autonomie_financiere'] ?? null,
                'liquidity_ratio' => $r['ratio_de_liquidite'] ?? null,
                // Pour les dettes financières : CAF en % du CA, et dettes financières (hors découverts) ÷ CAF.
                'caf_margin' => $confidential ? null : ($r['caf_sur_ca'] ?? null),
                'repayment_capacity' => $r['capacite_de_remboursement'] ?? null,
                'confidentiality' => $r['confidentiality'] ?? null,
            ];
        }, (array) $response->json('results', []));
    }
}
