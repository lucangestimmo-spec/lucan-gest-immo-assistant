<?php

namespace App\Services\Rachats;

/**
 * Étape 4 bis : capacité de financement indicative, calculée par le code (jamais par l'IA).
 *   annuité max   = part_annuite % de l'EBE après IS
 *   dette possible = le plus petit de (multiple × EBE) et du capital remboursable avec l'annuité max
 *   prix max       = apport max + dette possible (+ crédit vendeur)
 *   apport nécessaire = prix demandé − dette possible (− crédit vendeur)
 *   finançable     = oui jusqu'à l'apport max, limite jusqu'à + marge_limite %, non au-delà.
 * Estimation à valider avec le banquier et l'expert-comptable.
 */
class Financing
{
    public const MENTION = 'Estimation à valider avec le banquier et l\'expert-comptable.';

    /** @param  array{duree_annees: int, taux: float, taux_is: float, part_annuite: float, multiple_ebe_max: float, marge_limite: float, apport_min: int, apport_max: int}  $params */
    public function __construct(private array $params) {}

    public static function fromConfig(): self
    {
        return new self((array) config('veille_entreprises.financement') + [
            'apport_min' => (int) config('veille_entreprises.apport.min'),
            'apport_max' => (int) config('veille_entreprises.apport.max'),
        ]);
    }

    /**
     * @return array{annuite_max: int, dette_possible: int, prix_max_estime: int, apport_necessaire: ?int, finançable: ?string, mention: string}
     */
    public function compute(int $ebe, ?int $price = null, int $vendorCredit = 0): array
    {
        $ebe = max(0, $ebe);
        $annuity = $ebe * (1 - $this->params['taux_is'] / 100) * $this->params['part_annuite'] / 100;
        $rate = $this->params['taux'] / 100;
        $years = (int) $this->params['duree_annees'];
        $repayable = $rate > 0 ? $annuity * (1 - (1 + $rate) ** -$years) / $rate : $annuity * $years;
        $debt = (int) round(min($this->params['multiple_ebe_max'] * $ebe, $repayable));

        $needed = $price !== null ? max(0, $price - $debt - $vendorCredit) : null;
        $max = (int) $this->params['apport_max'];

        return [
            'annuite_max' => (int) round($annuity),
            'dette_possible' => $debt,
            'prix_max_estime' => $max + $debt + $vendorCredit,
            'apport_necessaire' => $needed,
            'finançable' => match (true) {
                $needed === null => null,
                $needed <= $max => 'oui',
                $needed <= $max * (1 + $this->params['marge_limite'] / 100) => 'limite',
                default => 'non',
            },
            'mention' => self::MENTION,
        ];
    }
}
