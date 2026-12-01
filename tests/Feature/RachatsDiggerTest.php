<?php

namespace Tests\Feature;

use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Services\Rachats\Digger;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Veille Rachat, étape 3 bis : éligibilité, fourchette d'EBE (modèle, sinon secteur), verdict au seuil,
 * EBE récent qui arrête la fouille, sociétés liées, INPI, plafonds du mois.
 */
class RachatsDiggerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private array $accounts = [];

    private array $answer = [];

    private int $inputTokens = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(7, 0));
        Sleep::fake();
        config(['veille_entreprises.inpi.username' => null, 'veille_entreprises.inpi.password' => null]);
        $this->accounts = [
            $this->exercise('2025-12-31', 0, 0, 'Partiellement confidentiel (RAPCAC)'),
            $this->exercise('2019-12-31', 2100000, 190000, 'Public'),
        ];
        $this->answer = [
            'fourchette' => ['bas' => 250000, 'haut' => 380000],
            'confiance' => 'moyenne',
            'elements' => [['fait' => 'Référencée chez Carrefour Provence depuis 2024', 'source' => 'https://www.lsa-conso.fr/article']],
            'a_verifier' => ['Montant des remontées de dividendes vers la holding'],
            'resume' => 'Marque bien implantée en GMS régionale.',
        ];
    }

    public function test_eligible_when_ebe_is_unknown_and_revenue_or_headcount_is_large_enough(): void
    {
        $digger = app(Digger::class);
        $make = fn (array $attributes, string $band = '12') => new AcquisitionTarget($this->attributes($attributes, $band));

        $this->assertTrue($digger->isEligible($make(['revenue' => 3_000_000])));
        $this->assertTrue($digger->isEligible($make(['revenue' => 3_000_000, 'ebe' => 60000, 'ebe_source' => 'comptes_anciens'])));
        $this->assertTrue($digger->isEligible($make(['revenue' => null], '11')), 'CA inconnu, 10 à 19 salariés');
        $this->assertFalse($digger->isEligible($make(['revenue' => null], '03')), 'CA inconnu, 6 à 9 salariés');
        $this->assertFalse($digger->isEligible($make(['revenue' => 1_500_000])));
        $this->assertFalse($digger->isEligible($make(['revenue' => 3_000_000, 'triaged_at' => null])), 'Pas encore triée');
        $this->assertFalse($digger->isEligible($make(['revenue' => 3_000_000, 'status' => 'ecarte'])), 'Écartée par le tri');
        $this->assertFalse($digger->isEligible($make(['revenue' => 3_000_000, 'ebe' => 420000, 'ebe_source' => 'comptes_publies'])));
    }

    public function test_dig_records_the_model_range_with_sources_and_passes_the_threshold(): void
    {
        $this->fakeSources();
        $target = $this->target(['revenue' => 3_000_000]);

        $result = app(Digger::class)->dig($target);

        $target->refresh();
        $this->assertSame([null, 250000, 380000, 'fouille'], [$target->ebe, $target->ebe_low, $target->ebe_high, $target->ebe_source]);
        $dig = $target->details['fouille'];
        $this->assertSame(['retenue', 'moyenne'], [$dig['verdict'], $dig['confiance']]);
        $this->assertSame('https://www.lsa-conso.fr/article', $dig['elements'][0]['source']);
        $this->assertSame(['Montant des remontées de dividendes vers la holding'], $dig['a_verifier']);
        $this->assertSame(['bas' => 150000, 'haut' => 360000], array_intersect_key($dig['fourchette_secteur'], ['bas' => 1, 'haut' => 1]), '3 M€ × 5 % et 12 %');
        $this->assertSame('1039B', $dig['fourchette_secteur']['marge']['naf_level']);
        $this->assertEqualsWithDelta(0.002 * 5 + 0.002 + 0.02, $dig['cout_usd'], 0.0001);
        $this->assertSame('fouillees', $result['statut']);
        $this->assertStringContainsString('EBE estimé entre 250 k€ et 380 k€ — retenue', $result['ligne']);

        // Le modèle a reçu la holding et ses comptes, l'ancien exercice public et la fourchette du secteur.
        Http::assertSent(function (Request $request) {
            $prompt = $request['messages'][0]['content'] ?? '';

            return str_contains($request->url(), 'anthropic') && str_contains($prompt, 'HOLDING VENTOUX')
                && str_contains($prompt, '"ebe":190000') && str_contains($prompt, '"naf_level":"1039B"')
                && $request['tools'][0]['type'] === 'web_search_20260209';
        });
    }

    public function test_incoherent_model_range_falls_back_to_the_sector_range_and_sets_the_verdict(): void
    {
        $this->answer['fourchette'] = ['bas' => 400000, 'haut' => 300000];
        $this->fakeSources();
        $target = $this->target(['revenue' => 3_000_000]);

        app(Digger::class)->dig($target);

        $this->assertSame([150000, 360000], [$target->refresh()->ebe_low, $target->ebe_high]);
        $this->assertSame('ebe_a_confirmer', $target->details['fouille']['verdict'], 'Fourchette à cheval sur 200 k€');
        $this->assertSame('ecartee', Digger::verdict(60000, 180000));
        $this->assertSame('retenue', Digger::verdict(200000, 300000));
    }

    public function test_recent_published_ebe_stops_the_dig_without_calling_the_model(): void
    {
        $this->accounts = [$this->exercise('2024-12-31', 3100000, 410000, 'Public')];
        $this->fakeSources();
        $target = $this->target(['revenue' => 3_000_000]);

        $result = app(Digger::class)->dig($target);

        $this->assertSame([410000, 'comptes_publies', '2024'], [$target->refresh()->ebe, $target->ebe_source, $target->accounts_year]);
        $this->assertStringContainsString('EBE publié trouvé (2024)', $result['ligne']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'anthropic'));
    }

    public function test_on_demand_dig_of_a_company_that_is_not_for_sale_records_it_without_automatic_analysis(): void
    {
        $this->accounts = [$this->exercise('2024-12-31', 3100000, 410000, 'Public')];
        $this->fakeSources();
        Http::fake(['bodacc-datadila.opendatasoft.com/*' => Http::response([])]);

        $this->artisan('rachats:fouiller', ['cible' => ['111111111']])->assertSuccessful();

        $target = AcquisitionTarget::where('siren', '111111111')->sole();
        $this->assertSame(['demande', 410000, 'comptes_publies'], [$target->type, $target->ebe, $target->ebe_source]);
        $this->assertNotNull($target->dug_at);
        $this->assertSame([], app(Digger::class)->digEligible()['fouillees'], 'Jamais refouillée ni analysée d\'office');
    }

    public function test_monthly_dig_limit_and_budget_refuse_without_any_call(): void
    {
        $this->fakeSources();
        config(['veille_entreprises.fouille.max_par_mois' => 1]);
        AgentRun::create(['agent' => 'rachats-fouille', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 0, 'output_tokens' => 0]);
        $target = $this->target(['revenue' => 3_000_000]);

        $this->assertStringContainsString('limite de 1 fouilles', app(Digger::class)->dig($target)['ligne']);

        config(['veille_entreprises.fouille.max_par_mois' => 30, 'veille_entreprises.max_usd_par_mois' => 0.3]);
        $this->assertStringContainsString('budget IA du mois atteint', app(Digger::class)->dig($target)['ligne']);

        $this->assertNull($target->refresh()->dug_at);
        Http::assertNothingSent();
    }

    public function test_automatic_dig_starts_with_agrifood_then_largest_revenue_within_the_monthly_limit(): void
    {
        $this->fakeSources();
        config(['veille_entreprises.fouille.max_par_mois' => 2]);
        $this->target(['name' => 'Conseil 9 M', 'sector' => 'autre', 'revenue' => 9_000_000], '12', '333333333');
        $this->target(['name' => 'Agro 3 M', 'revenue' => 3_000_000], '12', '111111111');
        $this->target(['name' => 'Agro CA inconnu', 'revenue' => null], '11', '444444444');
        $this->target(['name' => 'Agro 5 M', 'revenue' => 5_000_000], '12', '222222222');

        $report = app(Digger::class)->digEligible();

        $this->assertSame(['Agro 5 M', 'Agro 3 M'], array_map(fn ($line) => explode(' : ', substr($line, strpos($line, ' ') + 1))[0], $report['fouillees']));
        $this->assertStringContainsString('Agro CA inconnu : limite de 2 fouilles', $report['refus'][0]);
        $this->assertNull(AcquisitionTarget::where('siren', '333333333')->value('dug_at'));
    }

    public function test_dig_costing_more_than_one_dollar_is_logged(): void
    {
        Log::spy();
        $this->inputTokens = 500_000; // 1 $ de tokens en entrée, plus les recherches
        $this->fakeSources();
        $target = $this->target(['revenue' => 3_000_000]);

        app(Digger::class)->dig($target);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($message, 'a coûté 1.022 $') && $context['cible'] === $target->id);
    }

    public function test_inpi_filed_accounts_are_read_only_when_credentials_are_configured(): void
    {
        config(['veille_entreprises.inpi.username' => 'guillaume@example.fr', 'veille_entreprises.inpi.password' => 'secret']);
        $this->fakeSources();

        app(Digger::class)->dig($this->target(['revenue' => 3_000_000]));
        app(Digger::class)->dig($this->target(['revenue' => 3_000_000], '12', '222222222'));

        $this->assertCount(1, Http::recorded(fn (Request $request) => str_contains($request->url(), '/sso/login')), 'Jeton INPI gardé entre deux fouilles');
        $this->assertCount(2, Http::recorded(fn (Request $request) => str_contains($request->url(), '/companies/') && $request->header('Authorization') === ['Bearer jeton-inpi']));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/sso/login') && $request['username'] === 'guillaume@example.fr');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'anthropic') && str_contains($request['messages'][0]['content'], '"closing_date":"2025-12-31","filed_on":"2026-06-30","confidentiality":"Partiellement confidentiel"'));
    }

    private function target(array $attributes, string $band = '12', string $siren = '111111111'): AcquisitionTarget
    {
        return AcquisitionTarget::create($this->attributes($attributes, $band, $siren));
    }

    private function attributes(array $attributes, string $band = '12', string $siren = '111111111'): array
    {
        return $attributes + [
            'siren' => $siren, 'name' => 'CONSERVERIE DU VENTOUX', 'type' => 'a_vendre', 'source' => 'bodacc', 'sector' => 'agroalimentaire',
            'naf' => '10.39B', 'department' => '84', 'zone' => 'prioritaire', 'ebe_source' => 'inconnu', 'status' => 'nouveau', 'enriched_at' => now(), 'triaged_at' => now(),
            'details' => ['entreprise' => ['headcount_band' => $band]],
        ];
    }

    private function fakeSources(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'recherche-entreprises.api.gouv.fr/search?q=*' => fn (Request $request) => Http::response(['results' => [match ($request['q']) {
                '999999999' => ['siren' => '999999999', 'nom_complet' => 'HOLDING VENTOUX', 'activite_principale' => '64.20Z', 'siege' => ['libelle_commune' => 'CARPENTRAS'], 'dirigeants' => []],
                default => ['siren' => $request['q'], 'nom_complet' => 'CONSERVERIE DU VENTOUX', 'activite_principale' => '10.39B', 'tranche_effectif_salarie' => '12',
                    'siege' => ['departement' => '84'], 'dirigeants' => [['denomination' => 'HOLDING VENTOUX', 'siren' => '999999999', 'qualite' => 'Président de SAS']]],
            }]]),
            'data.economie.gouv.fr/api/explore/v2.1/catalog/datasets/ratios_inpi_bce/*' => fn (Request $request) => Http::response(['results' => $request['limit'] === 1
                ? [$this->exercise('2025-12-31', 900000, 350000, 'Public', '999999999')]
                : $this->accounts]),
            'data.economie.gouv.fr/api/explore/v2.1/catalog/datasets/ratios_inpi_bce_sectors/*' => Http::response(['results' => [
                ['classe_naf' => '10', 'classe_ca' => '2M-10M', 'exercice' => '2021', 'part_ca_ebe_q25' => 2.81, 'part_ca_ebe_q50' => 6.71, 'part_ca_ebe_q75' => 12.24],
                ['classe_naf' => '1039B', 'classe_ca' => '2M-10M', 'exercice' => '2021', 'part_ca_ebe_q25' => 5.0, 'part_ca_ebe_q50' => 8.0, 'part_ca_ebe_q75' => 12.0],
            ]]),
            'registre-national-entreprises.inpi.fr/api/sso/login' => Http::response(['token' => 'jeton-inpi']),
            'registre-national-entreprises.inpi.fr/api/companies/*' => Http::response(['bilans' => [
                ['dateCloture' => '2025-12-31', 'dateDepot' => '2026-06-30', 'confidentiality' => 'Partiellement confidentiel', 'typeBilan' => 'C', 'deleted' => false],
            ]]),
            'api.anthropic.com/*' => fn () => Http::response([
                'content' => [
                    ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => ['query' => 'Conserverie du Ventoux GMS']],
                    ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => []],
                    ['type' => 'server_tool_use', 'id' => 'srv_2', 'name' => 'web_search', 'input' => ['query' => 'Conserverie du Ventoux recrutement']],
                    ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_2', 'content' => []],
                    ['type' => 'text', 'text' => json_encode($this->answer)],
                ],
                'usage' => ['input_tokens' => $this->inputTokens, 'output_tokens' => 200],
            ]),
        ]);
    }

    private function exercise(string $closing, int $revenue, int $ebe, string $confidentiality, string $siren = '111111111'): array
    {
        return [
            'siren' => $siren, 'date_cloture_exercice' => $closing, 'chiffre_d_affaires' => $revenue, 'ebe' => $ebe, 'resultat_net' => 50000,
            'marge_ebe' => $revenue ? round($ebe / $revenue * 100, 2) : null, 'taux_d_endettement' => 80.0, 'autonomie_financiere' => 30.0,
            'ratio_de_liquidite' => 150.0, 'confidentiality' => $confidentiality,
        ];
    }
}
