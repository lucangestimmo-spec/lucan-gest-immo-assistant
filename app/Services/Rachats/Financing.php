<?php

namespace App\Services\Rachats;

use App\Models\AcquisitionTarget;

/**
 * Étape 4 bis : capacité de financement indicative, calculée par le code (jamais par l'IA).
 *   annuité max   = part_annuite % de l'EBE après IS
 *   dette totale possible (plafond) = le plus petit de (multiple × EBE) et du capital remboursable avec
 *                    l'annuité max, dette existante de la cible comprise
 *   coût total     = prix des titres + dette financière nette existante
 *   apport nécessaire = coût total − dette totale possible (− crédit vendeur)
 *   prix max des titres = apport max + dette totale possible (+ crédit vendeur) − dette nette existante
 *   finançable     = oui jusqu'à l'apport max, limite jusqu'à + marge_limite %, non au-delà.
 * Dette existante au-delà du plafond : « surendettée », la part d'apport qui la réduit est affichée
 * quand elle dépasse surendettement_mention_min.
 * Estimation à valider avec le banquier et l'expert-comptable.
 */
class Financing
{
    public const MENTION = 'Estimation à valider avec le banquier et l\'expert-comptable.';

    public const SYMBOLIC_PRICE = 'surendettée : reprise possible à l\'euro symbolique si la banque garde la dette existante';

    /** @param  array{duree_annees: int, taux: float, taux_is: float, part_annuite: float, multiple_ebe_max: float, marge_limite: float, surendettement_mention_min: int, apport_min: int, apport_max: int}  $params */
    public function __construct(private array $params) {}

    /** EBE de référence d'une cible : publié, de l'annonce ou ancien ; fourchette basse d'une fouille. */
    public static function referenceEbe(AcquisitionTarget $target): ?int
    {
        return $target->ebe_source === 'fouille' ? $target->ebe_low : $target->ebe;
    }

    /**
     * Financement d'une cible sur son EBE de référence, en tenant compte de sa dette financière nette.
     * Sans prix demandé, prix estimé des titres = EBE × multiple − dette nette (notation.multiple_ebe_defaut).
     *
     * @return array<string, mixed>|null null si l'EBE est inconnu
     */
    public static function forTarget(AcquisitionTarget $target): ?array
    {
        $ebe = self::referenceEbe($target);
        if ($ebe === null) {
            return null;
        }
        $listing = (array) ($target->details['annonce'] ?? []);
        $asked = isset($listing['prix']) ? (int) $listing['prix'] : null;
        $netDebt = (int) ($target->details['dette_nette']['montant'] ?? 0);
        $price = $asked ?? max(0, (int) round(max(0, $ebe) * (float) config('veille_entreprises.notation.multiple_ebe_defaut') - $netDebt));

        return self::fromConfig()->compute($ebe, $price, (int) ($listing['credit_vendeur'] ?? 0), $netDebt)
            + [
                'prix_retenu' => $price, 'prix_estime' => $asked === null, 'dette_nette_connue' => isset($target->details['dette_nette']),
                'prix_titres_mention' => $price === 0 ? self::SYMBOLIC_PRICE : null,
            ];
    }

    public static function fromConfig(): self
    {
        return new self((array) config('veille_entreprises.financement') + [
            'apport_min' => (int) config('veille_entreprises.apport.min'),
            'apport_max' => (int) config('veille_entreprises.apport.max'),
        ]);
    }

    /**
     * @param  ?int  $price  prix des titres
     * @param  int  $existingDebt  dette financière nette de la cible (négative = trésorerie nette, sans effet sur le plafond)
     * @return array{annuite_max: int, plafond_dette: int, dette_existante: int, dette_possible: int, prix_max_estime: int, cout_total: ?int, apport_necessaire: ?int, surendettement: ?int, surendettement_mention: ?string, finançable: ?string, mention: string}
     */
    public function compute(int $ebe, ?int $price = null, int $vendorCredit = 0, int $existingDebt = 0): array
    {
        $ebe = max(0, $ebe);
        $annuity = $ebe * (1 - $this->params['taux_is'] / 100) * $this->params['part_annuite'] / 100;
        $rate = $this->params['taux'] / 100;
        $years = (int) $this->params['duree_annees'];
        $repayable = $rate > 0 ? $annuity * (1 - (1 + $rate) ** -$years) / $rate : $annuity * $years;
        $ceiling = (int) round(min($this->params['multiple_ebe_max'] * $ebe, $repayable));
        $debt = max(0, $ceiling - max(0, $existingDebt));
        $excess = max(0, $existingDebt - $ceiling);

        $total = $price !== null ? $price + $existingDebt : null;
        $needed = $total !== null ? max(0, $total - $ceiling - $vendorCredit) : null;
        $max = (int) $this->params['apport_max'];

        return [
            'annuite_max' => (int) round($annuity),
            'plafond_dette' => $ceiling,
            'dette_existante' => $existingDebt,
            // Dette d'acquisition encore possible une fois la dette existante reprise.
            'dette_possible' => $debt,
            'prix_max_estime' => max(0, $max + $ceiling + $vendorCredit - $existingDebt),
            'cout_total' => $total,
            'apport_necessaire' => $needed,
            'surendettement' => $excess ?: null,
            'surendettement_mention' => $excess > (int) $this->params['surendettement_mention_min'] && $needed !== null
                ? 'surendettée : dont '.number_format($excess / 1000, 0, ',', ' ').' k€ d\'apport pour réduire la dette existante'
                : null,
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
