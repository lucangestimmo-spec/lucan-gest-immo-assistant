<?php

namespace Tests\Feature;

use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Models\StrategyVersion;
use App\Services\Rachats\Financing;
use App\Services\Rachats\Scorer;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Veille Rachat, étape 4 : fiche par le grand modèle des cibles gardées par le tri, note sur 100 calculée par
 * le code critère par critère, financement sur l'EBE de référence et la dette nette ; la fourchette d'une
 * fouille peut encore écarter la cible, jamais un prix estimé.
 */
class RachatsScorerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private array $triage = ['pertinent' => true, 'secteur' => 'agroalimentaire', 'departement' => null, 'raison' => 'Conserverie provençale'];

    private array $card = [
        'sous_secteur' => 'tapenades et tartinables', 'murs' => 'vendables_a_part',
        'potentiel_ia' => 8, 'raison_potentiel_ia' => 'Pas de vente en ligne, catalogue PDF',
        'pistes_ia' => ['vente en ligne', 'marketplaces', 'prospection GMS automatisée'],
        'qualite' => 6, 'raison_qualite' => 'Marque régionale, deux enseignes GMS',
        'murs_synergies' => 4, 'raison_murs_synergies' => 'Murs en SCI vendables',
        'points_forts' => ['marque connue en PACA'], 'points_faibles' => ['dépendance à 2 enseignes'],
        'synergies' => 'Gamme apéritif proche d\'Olive et Marius', 'prochaine_action' => 'Demander le dossier',
        'resume' => 'Conserverie rentable.', 'confiance' => 0.8,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(7, 0));
    }

    public function test_terre_et_mer_total_cost_includes_its_existing_debt_and_shows_the_overindebtedness(): void
    {
        $this->fakeClaude();
        $target = $this->target(['name' => 'TERRE & MER PRODUCTION (MHPP)', 'revenue' => 10_531_967, 'ebe' => 393_369, 'details' => [
            'dette_nette' => ['montant' => 1_788_997, 'dettes_financieres' => 1_788_997, 'tresorerie' => null, 'annee' => '2025', 'source' => 'ratios', 'note' => 'dette nette surestimée (sans trésorerie)'],
        ]], '342790771');

        app(Scorer::class)->run();

        $financing = $target->refresh()->details['fiche']['financement'];
        // Prix des titres 393 369 × 5 − 1 788 997 = 177 848 € ; coût total 1 966 845 € ; dette totale possible ≈ 1 043 103 €
        // (annuité 177 016 € sur 7 ans à 4,5 %) ; apport ≈ 923 742 € : « oui », dont ≈ 745 894 € pour réduire la dette existante.
        $this->assertSame([177_848, 1_966_845, 'oui'], [$financing['prix_retenu'], $financing['cout_total'], $financing['finançable']]);
        $this->assertEqualsWithDelta(1_043_103, $financing['plafond_dette'], 5);
        $this->assertEqualsWithDelta(923_742, $financing['apport_necessaire'], 5);
        $this->assertEqualsWithDelta(745_894, $financing['surendettement'], 5);
        $this->assertSame('surendettée : dont 746 k€ d\'apport pour réduire la dette existante', $financing['surendettement_mention']);
        $this->assertNull($financing['prix_titres_mention']);
        $this->assertSame(['ratios', 'dette nette surestimée (sans trésorerie)'], [$target->details['fiche']['dette_nette']['source'], $target->details['fiche']['dette_nette_mention']]);
    }

    public function test_maison_bremond_shares_never_go_below_zero_and_are_offered_for_a_symbolic_euro(): void
    {
        $this->fakeClaude();
        $target = $this->target(['name' => 'MAISON BREMOND 1830', 'revenue' => 9_213_375, 'ebe' => 330_090, 'details' => [
            'dette_nette' => ['montant' => 1_895_787, 'dettes_financieres' => 1_895_787, 'tresorerie' => null, 'annee' => '2025', 'source' => 'ratios'],
        ]], '502734668');

        app(Scorer::class)->run();

        $financing = $target->refresh()->details['fiche']['financement'];
        // 330 090 × 5 = 1 650 450 € < 1 895 787 € de dette : titres à 0 ; coût total = la dette ; apport ≈ 1 895 787 − 875 305.
        $this->assertSame([0, 1_895_787, Financing::SYMBOLIC_PRICE], [$financing['prix_retenu'], $financing['cout_total'], $financing['prix_titres_mention']]);
        $this->assertEqualsWithDelta(1_020_482, $financing['apport_necessaire'], 5);
        $this->assertSame('oui', $financing['finançable']);
        // Prix maximum des titres : 1 100 000 + 875 305 − 1 895 787 ≈ 79 518 €.
        $this->assertEqualsWithDelta(79_518, $financing['prix_max_estime'], 5);
    }

    public function test_score_is_capped_at_50_when_both_ebe_and_revenue_are_unknown(): void
    {
        $this->fakeClaude();
        $brioches = $this->target(['name' => 'BRIOCHES ET PAINS', 'revenue' => null, 'ebe' => null, 'ebe_source' => 'inconnu', 'accounts_year' => null]);
        $revenueKnown = $this->target(['revenue' => 2_500_000, 'ebe' => null, 'ebe_source' => 'inconnu'], '222222222');

        app(Scorer::class)->run();

        // Barème : 18,4 + 20 + 16 + 9 + 5 + 2 = 70,4 → 70, plafonné à 50.
        $this->assertSame(50, $brioches->refresh()->score);
        $this->assertSame(['critere' => 'plafond', 'points' => -20, 'max' => 0, 'raison' => 'note plafonnée à 50/100 : EBE et CA inconnus (barème : 70)'],
            last($brioches->details['fiche']['detail_score']));
        $this->assertSame(70, $revenueKnown->refresh()->score, 'Un CA connu suffit à lever le plafond');
    }

    public function test_ateliers_bio_de_provence_is_scored_not_financeable_on_its_estimated_price_instead_of_being_discarded(): void
    {
        $this->fakeClaude();
        $target = $this->target(['name' => 'ATELIERS BIO DE PROVENCE', 'naf' => '10.73Z', 'revenue' => 7_087_821, 'ebe' => 564_544, 'details' => [
            'dette_nette' => ['montant' => 1_095_100, 'dettes_financieres' => 1_095_100, 'tresorerie' => null, 'annee' => '2025', 'source' => 'ratios'],
        ]], '448199877');

        app(Scorer::class)->run();

        $target->refresh();
        $financing = $target->details['fiche']['financement'];
        $this->assertSame(['nouveau', 'non', true, 1_727_620], [$target->status, $financing['finançable'], $financing['prix_estime'], $financing['prix_retenu']]);
        $this->assertNotNull($target->score);
        $this->assertSame(17.5, $target->details['fiche']['detail_score'][0]['points'], 'Rentabilité pleine, finançabilité 0 : la note baisse');
    }

    public function test_dig_range_below_threshold_discards_the_target_before_its_card(): void
    {
        $this->fakeClaude();
        $target = $this->target(['ebe' => null, 'ebe_source' => 'fouille', 'ebe_low' => 90_000, 'ebe_high' => 180_000]);

        app(Scorer::class)->run();

        $this->assertSame(['ecarte', 'fouille : EBE estimé sous 200 k€'], [$target->refresh()->status, $target->details['tri']['raison']]);
        Http::assertNothingSent();
    }

    public function test_large_ebe_without_price_is_scored_as_not_financeable_on_the_estimated_price(): void
    {
        $this->fakeClaude();
        $target = $this->target(['revenue' => 40_000_000, 'ebe' => 3_300_000]);

        app(Scorer::class)->run();

        $target->refresh();
        // Prix estimé 3,3 M€ × 5 = 16,5 M€ ; dette ≈ 8,75 M€ ; apport nécessaire ≈ 7,75 M€ : non finançable, mais notée (prix estimé).
        $this->assertSame(['nouveau', 'non', 16_500_000], [$target->status, $target->details['fiche']['financement']['finançable'], $target->details['fiche']['prix_estime']]);
        $this->assertStringContainsString('finançable : non (prix estimé à 16,50 M€)', $target->details['fiche']['detail_score'][0]['raison']);
        // Rentabilité plafonnée à 1, finançabilité 0 : 17,5 points sur 35.
        $this->assertSame(17.5, $target->details['fiche']['detail_score'][0]['points']);
    }

    public function test_unknown_ebe_counts_the_unknown_price_share_only_when_the_price_is_unknown_too(): void
    {
        $this->fakeClaude();
        $noPrice = $this->target(['ebe' => null, 'ebe_source' => 'inconnu']);
        $withPrice = $this->target(['ebe' => null, 'ebe_source' => 'inconnu', 'details' => ['annonce' => ['prix' => 1_500_000]]], '222222222');

        app(Scorer::class)->run();

        // (0,3 + 0,75) / 2 × 35 = 18,375 → 18,4 ; avec un prix mais sans EBE : (0,3 + 0,3) / 2 × 35 = 10,5.
        $this->assertSame(18.4, $noPrice->refresh()->details['fiche']['detail_score'][0]['points']);
        $this->assertSame(10.5, $withPrice->refresh()->details['fiche']['detail_score'][0]['points']);
    }

    public function test_retained_target_gets_a_card_and_a_score_computed_criterion_by_criterion(): void
    {
        $this->fakeClaude();
        StrategyVersion::create(['version' => 1, 'content' => 'Priorité : reprendre une PME agroalimentaire en Provence.', 'status' => 'active']);
        AcquisitionTarget::create(['siren' => '999999999', 'name' => 'Biscuiterie écartée', 'type' => 'a_vendre', 'source' => 'annonce', 'sector' => 'agroalimentaire', 'status' => 'ecarte', 'score' => 55,
            'details' => ['decision' => ['choix' => 'Pas intéressé', 'raison' => 'trop loin de mes marques']]]);
        $target = $this->target();

        $report = app(Scorer::class)->run();

        $target->refresh();
        // Prix estimé 420 000 × 5 = 2,1 M€, apport nécessaire ≈ 986 k€ : finançable « oui ».
        // Rentabilité 420/500 × 1,0 = 0,84 et finançable 1 : (0,84 + 1) / 2 × 35 = 32,2 ; secteur 20 ; IA 8/10 × 20 = 16 ;
        // qualité 6/10 × 15 = 9 ; zone prioritaire 5 ; murs et synergies 4/10 × 5 = 2. Total 84,2 → 84.
        $this->assertSame(84, $target->score);
        $this->assertSame([32.2, 20, 16, 9, 5, 2], array_column($target->details['fiche']['detail_score'], 'points'));
        $this->assertSame(['#'.$target->id.' CONSERVERIE DU VENTOUX : 84/100'], $report['notees']);

        $sheet = $target->details['fiche'];
        $this->assertSame(['nouveau', 68, 'vendables_a_part', 'tapenades et tartinables'], [$target->status, $sheet['age_dirigeant'], $sheet['murs'], $sheet['sous_secteur']]);
        $this->assertSame(189_000, $sheet['financement']['annuite_max']);
        $this->assertSame(['oui', true, 2_100_000], [$sheet['financement']['finançable'], $sheet['financement']['prix_estime'], $sheet['prix_estime']]);
        $this->assertNull($sheet['prix_annonce']);
        $this->assertSame(['vente en ligne', 'marketplaces', 'prospection GMS automatisée'], $sheet['pistes_ia']);

        Http::assertSent(fn (Request $request) => $request['model'] === 'claude-sonnet-5-5'
            && str_contains($request['messages'][0]['content'], 'Priorité : reprendre une PME agroalimentaire en Provence.')
            && str_contains($request['messages'][0]['content'], 'Biscuiterie écartée (agroalimentaire, 55/100) : Pas intéressé — trop loin de mes marques')
            && str_contains($request['messages'][0]['content'], '"annuite_max":189000')
            && str_contains($request['system'], 'Apport disponible pour un rachat : 800 k€ à 1 100 k€.'));
    }

    public function test_dug_range_uses_its_low_bound_and_the_dig_coefficient(): void
    {
        $this->fakeClaude();
        $target = $this->target(['ebe' => null, 'ebe_source' => 'fouille', 'ebe_low' => 250_000, 'ebe_high' => 380_000]);

        app(Scorer::class)->run();

        $target->refresh();
        // Prix estimé 1,25 M€, finançable « oui » : (250/500 × 0,7 = 0,35 + 1) / 2 × 35 = 23,625 → 23,6 (arrondi au dixième).
        $this->assertSame(23.6, $target->details['fiche']['detail_score'][0]['points']);
        $this->assertSame(['bas' => 250_000, 'haut' => 380_000], $target->details['fiche']['ebe_fourchette']);
        // Financement calculé sur la fourchette basse : 250 000 × 0,75 × 0,60.
        $this->assertSame(112_500, $target->details['fiche']['financement']['annuite_max']);
    }

    public function test_dug_target_is_scored_again_and_budget_suspends_scoring(): void
    {
        $this->fakeClaude();
        $rescored = $this->target(['scored_at' => now()->subDay(), 'dug_at' => now(), 'score' => 40]);
        $alreadyScored = $this->target(['scored_at' => now(), 'score' => 40], '222222222');

        app(Scorer::class)->run();

        $this->assertSame(84, $rescored->refresh()->score);
        $this->assertSame(40, $alreadyScored->refresh()->score);

        AgentRun::create(['agent' => 'rachats-fiche', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 7_500_000, 'output_tokens' => 0]);
        $waiting = $this->target([], '444444444');

        $report = app(Scorer::class)->run();

        $this->assertSame(['budget IA du mois atteint : notation suspendue'], $report['erreurs']);
        $this->assertNull($waiting->refresh()->scored_at);
    }

    private function target(array $attributes = [], string $siren = '111111111'): AcquisitionTarget
    {
        return AcquisitionTarget::create($attributes + [
            'siren' => $siren, 'name' => 'CONSERVERIE DU VENTOUX', 'type' => 'a_vendre', 'source' => 'bodacc', 'sector' => 'agroalimentaire',
            'naf' => '10.39B', 'department' => '84', 'zone' => 'prioritaire', 'revenue' => 3_200_000, 'ebe' => 420_000,
            'ebe_source' => 'comptes_publies', 'accounts_year' => '2025', 'enriched_at' => now(), 'triaged_at' => now(),
            'details' => ['entreprise' => ['headcount_band' => '12', 'oldest_manager_birth_year' => 1958, 'city' => 'CARPENTRAS']],
        ]);
    }

    private function fakeClaude(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/*' => fn (Request $request) => Http::response([
                'content' => [['type' => 'text', 'text' => json_encode($request['model'] === 'claude-haiku-5-5' ? $this->triage : $this->card)]],
                'usage' => ['input_tokens' => 2000, 'output_tokens' => 300],
            ]),
        ]);
    }
}
