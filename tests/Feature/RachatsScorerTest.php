<?php

namespace Tests\Feature;

use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Models\StrategyVersion;
use App\Services\Rachats\Scorer;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Veille Rachat, étape 4 : filtre sans IA, tri par le petit modèle, fiche par le grand modèle,
 * note sur 100 calculée par le code critère par critère, financement sur l'EBE de référence.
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

    public function test_known_ebe_below_threshold_or_unfinanceable_price_is_discarded_without_ai(): void
    {
        $this->fakeClaude();
        $low = $this->target(['ebe' => 150_000]);
        $dug = $this->target(['ebe' => null, 'ebe_source' => 'fouille', 'ebe_low' => 90_000, 'ebe_high' => 180_000], '222222222');
        $expensive = $this->target(['ebe' => 420_000, 'details' => ['annonce' => ['prix' => 2_600_000]]], '333333333');

        $report = app(Scorer::class)->run();

        $this->assertSame(['ecarte', 'filtre', 'EBE connu sous 200 k€'], [$low->refresh()->status, $low->details['tri']['par'], $low->details['tri']['raison']]);
        $this->assertSame('fouille : EBE estimé sous 200 k€', $dug->refresh()->details['tri']['raison']);
        $this->assertSame('prix hors capacité de financement', $expensive->refresh()->details['tri']['raison']);
        $this->assertCount(3, $report['ecartees']);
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

    public function test_irrelevant_target_is_discarded_by_the_small_model_without_a_card(): void
    {
        $this->triage = ['pertinent' => false, 'secteur' => 'autre', 'raison' => 'Holding sans activité'];
        $this->fakeClaude();
        $target = $this->target();

        app(Scorer::class)->run();

        $this->assertSame(['ecarte', 'tri', 'Holding sans activité'], [$target->refresh()->status, $target->details['tri']['par'], $target->details['tri']['raison']]);
        Http::assertSentCount(1);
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
        Http::assertSent(fn (Request $request) => $request['model'] === 'claude-haiku-5-5' && $request['max_tokens'] === 2000);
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

    public function test_anonymous_listing_takes_sector_and_department_from_triage_and_respects_the_zone_rule(): void
    {
        $this->triage = ['pertinent' => true, 'secteur' => 'autre', 'departement' => '59', 'raison' => 'Logiciel B2B'];
        $this->fakeClaude();
        $listing = AcquisitionTarget::create([
            'listing_key' => 'fusacq.com|v1', 'name' => 'Éditeur de logiciels', 'type' => 'a_vendre', 'source' => 'annonce',
            'ebe' => 300_000, 'ebe_source' => 'annonce', 'enriched_at' => now(), 'details' => ['annonce' => ['region' => 'Nord']],
        ]);

        app(Scorer::class)->run();

        $this->assertSame(['ecarte', 'autre', '59', 'hors_zone', 'hors zone'], [$listing->refresh()->status, $listing->sector, $listing->department, $listing->zone, $listing->details['tri']['raison']]);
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
            'ebe_source' => 'comptes_publies', 'accounts_year' => '2025', 'enriched_at' => now(),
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
