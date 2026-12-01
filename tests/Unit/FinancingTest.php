<?php

namespace Tests\Unit;

use App\Services\Rachats\Financing;
use PHPUnit\Framework\TestCase;

/**
 * Capacité de financement (brief, étape 4 bis). Repères du brief à 4,5 % sur 7 ans, apport max 1,1 M€ :
 * EBE 200 k€ → prix max ≈ 1,6 M€ ; 420 k€ → ≈ 2,2 M€ ; 600 k€ → ≈ 2,7 M€.
 */
class FinancingTest extends TestCase
{
    private function financing(): Financing
    {
        return new Financing([
            'duree_annees' => 7, 'taux' => 4.5, 'taux_is' => 25, 'part_annuite' => 60,
            'multiple_ebe_max' => 3.5, 'marge_limite' => 15, 'surendettement_mention_min' => 50_000, 'apport_min' => 800_000, 'apport_max' => 1_100_000,
        ]);
    }

    public function test_brief_reference_points_for_the_maximum_price(): void
    {
        $this->assertEqualsWithDelta(1_600_000, $this->financing()->compute(200_000)['prix_max_estime'], 50_000);
        $this->assertEqualsWithDelta(2_200_000, $this->financing()->compute(420_000)['prix_max_estime'], 50_000);
        $this->assertEqualsWithDelta(2_700_000, $this->financing()->compute(600_000)['prix_max_estime'], 50_000);
    }

    public function test_annuity_and_debt_for_an_ebe_of_420_k(): void
    {
        $result = $this->financing()->compute(420_000, 2_100_000);

        // 420 000 × 0,75 × 0,60 = 189 000 ; capital remboursable en 7 ans à 4,5 % = 189 000 × 5,8927 ≈ 1 113 720 (< 3,5 × EBE).
        $this->assertSame(189_000, $result['annuite_max']);
        $this->assertEqualsWithDelta(1_113_720, $result['dette_possible'], 50);
        $this->assertEqualsWithDelta(986_280, $result['apport_necessaire'], 50);
        $this->assertSame('oui', $result['finançable']);
    }

    public function test_debt_is_capped_at_three_and_a_half_times_ebe_when_the_annuity_would_allow_more(): void
    {
        $longLoan = new Financing([
            'duree_annees' => 10, 'taux' => 0, 'taux_is' => 25, 'part_annuite' => 60,
            'multiple_ebe_max' => 3.5, 'marge_limite' => 15, 'surendettement_mention_min' => 50_000, 'apport_min' => 800_000, 'apport_max' => 1_100_000,
        ]);

        // 10 ans sans intérêts : 10 × 90 000 = 900 000 remboursables, plafonné à 3,5 × 200 000 = 700 000.
        $this->assertSame(700_000, $longLoan->compute(200_000)['dette_possible']);
    }

    public function test_financeable_thresholds_and_vendor_credit(): void
    {
        $debt = $this->financing()->compute(420_000)['dette_possible'];

        $this->assertSame('oui', $this->financing()->compute(420_000, $debt + 1_100_000)['finançable']);
        $this->assertSame('limite', $this->financing()->compute(420_000, $debt + 1_265_000)['finançable'], 'Jusqu\'à + 15 %');
        $this->assertSame('non', $this->financing()->compute(420_000, $debt + 1_266_000)['finançable']);
        $this->assertSame('oui', $this->financing()->compute(420_000, $debt + 1_266_000, 200_000)['finançable'], 'Le crédit vendeur réduit l\'apport');
        $this->assertSame(1_100_000 + $debt + 200_000, $this->financing()->compute(420_000, null, 200_000)['prix_max_estime']);
    }

    public function test_total_cost_includes_the_existing_net_debt_within_the_same_total_debt_ceiling(): void
    {
        $free = $this->financing()->compute(420_000, 2_000_000);
        $indebted = $this->financing()->compute(420_000, 1_500_000, 0, 500_000);
        $netCash = $this->financing()->compute(420_000, 2_000_000, 0, -300_000);

        // Dette totale possible ≈ 1 113 720 €, dette existante comprise : 500 k€ de dette pèsent comme 500 k€ de prix.
        $this->assertSame([2_000_000, 2_000_000], [$free['cout_total'], $indebted['cout_total']]);
        $this->assertSame($free['apport_necessaire'], $indebted['apport_necessaire']);
        $this->assertSame($free['plafond_dette'], $indebted['plafond_dette']);
        $this->assertEqualsWithDelta(1_113_720 - 500_000, $indebted['dette_possible'], 50);
        $this->assertSame($free['prix_max_estime'] - 500_000, $indebted['prix_max_estime']);
        $this->assertSame([1_700_000, $free['plafond_dette']], [$netCash['cout_total'], $netCash['plafond_dette']], 'Une trésorerie nette réduit le coût, pas le plafond');
        $this->assertNull($indebted['surendettement_mention']);
    }

    public function test_existing_debt_above_the_ceiling_is_reported_without_changing_the_thresholds(): void
    {
        $result = $this->financing()->compute(420_000, 100_000, 0, 1_500_000);

        // Coût 1,6 M€ − plafond ≈ 1 113 720 € = apport ≈ 486 280 €, dont ≈ 386 280 € pour réduire la dette existante.
        $this->assertSame('oui', $result['finançable']);
        $this->assertEqualsWithDelta(486_280, $result['apport_necessaire'], 50);
        $this->assertEqualsWithDelta(386_280, $result['surendettement'], 50);
        $this->assertSame('surendettée : dont 386 k€ d\'apport pour réduire la dette existante', $result['surendettement_mention']);
        $slight = $this->financing()->compute(420_000, 100_000, 0, 1_163_720);
        $this->assertEqualsWithDelta(50_000, $slight['surendettement'], 50);
        $this->assertNull($slight['surendettement_mention'], 'Pas de mention jusqu\'à 50 k€ (réglable)');
        $this->assertSame([0, 0], [$result['dette_possible'], $this->financing()->compute(420_000, null, 0, 3_000_000)['prix_max_estime']], 'Jamais négatifs');
    }

    public function test_unknown_price_gives_only_the_maximum_price_and_negative_ebe_gives_no_debt(): void
    {
        $unknown = $this->financing()->compute(420_000);
        $negative = $this->financing()->compute(-50_000, 500_000);

        $this->assertSame([null, null], [$unknown['apport_necessaire'], $unknown['finançable']]);
        $this->assertSame([0, 1_100_000, 500_000, 'oui'], [$negative['dette_possible'], $negative['prix_max_estime'], $negative['apport_necessaire'], $negative['finançable']]);
        $this->assertSame(Financing::MENTION, $unknown['mention']);
    }
}
