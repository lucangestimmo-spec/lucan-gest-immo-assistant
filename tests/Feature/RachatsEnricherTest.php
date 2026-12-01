<?php

namespace Tests\Feature;

use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Services\Rachats\Budget;
use App\Services\Rachats\Enricher;
use App\Services\Rachats\Sources\Inpi;
use App\Services\Rachats\Triage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Veille Rachat, étape 3 (sources gratuites, aucun appel à l'IA) : EBE des comptes publiés (confidentiel lu
 * comme inconnu, exercice ancien traité comme inconnu), sinon de l'annonce ; dette financière nette du dernier
 * bilan (INPI si configuré, sinon ratios publics) ; procédures passées.
 */
class RachatsEnricherTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** Exercices renvoyés par le jeu ratios_inpi_bce. */
    private array $accounts = [];

    /** Date de publication du dernier dépôt des comptes au BODACC. */
    private string $lastFiling = '2025-08-18';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(7, 0));
        Sleep::fake();
        config(['veille_entreprises.inpi.username' => null, 'veille_entreprises.inpi.password' => null]);
        $this->accounts = [
            $this->exercise('2025-12-31', 3200000, 420000, 'Public'),
            $this->exercise('2024-12-31', 3000000, 380000, 'Public'),
        ];
    }

    public function test_enriches_a_company_with_published_ebe_net_debt_and_past_procedures_without_ai(): void
    {
        $this->fakeSources();
        $target = $this->target();

        $report = app(Enricher::class)->run();

        $target->refresh();
        $this->assertSame([3200000, 420000, 'comptes_publies', '2025'], [$target->revenue, $target->ebe, $target->ebe_source, $target->accounts_year]);
        $this->assertSame([['date' => '2019-03-04', 'jugement' => 'Jugement arrêtant le plan de sauvegarde', 'url' => 'https://www.bodacc.fr/x']], $target->details['procedures']);
        $this->assertSame(1958, $target->details['entreprise']['oldest_manager_birth_year']);
        // Dettes financières = capacité de remboursement 2,5 × CAF (10 % de 3,2 M€ = 320 000) = 800 000 ; trésorerie inconnue.
        $this->assertSame(['montant' => 800_000, 'dettes_financieres' => 800_000, 'tresorerie' => null, 'annee' => '2025', 'source' => 'ratios',
            'note' => 'dette nette surestimée (sans trésorerie)'], $target->details['dette_nette']);
        $this->assertSame(['dernier_depot' => '2025-08-18', 'exercice' => '2024-12-31', 'retard' => false, 'message' => null], $target->details['depot_comptes']);
        $this->assertStringContainsString('CA 3 200 k€, EBE 420 k€ (comptes_publies 2025) ; dette nette 800 k€ (ratios 2025)', $report['enrichies'][0]);
        $this->assertNull($target->website, 'Le site est cherché au tri, pas ici');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'anthropic'));

        $this->assertSame([], app(Enricher::class)->run()['enrichies'], 'Une cible n\'est enrichie qu\'une fois');
    }

    public function test_last_accounts_filed_more_than_18_months_ago_are_flagged_as_a_possible_difficulty(): void
    {
        $this->lastFiling = '2025-05-29';
        $this->fakeSources();
        $target = $this->target();

        app(Enricher::class)->run();

        $filing = $target->refresh()->details['depot_comptes'];
        $this->assertTrue($filing['retard']);
        $this->assertSame('comptes non déposés ou déposés en retard : dernier dépôt publié le 2025-05-29, plus de 18 mois (signe possible de difficulté)', $filing['message']);
        $this->assertStringContainsString($filing['message'], Triage::summary($target), 'Donné au tri et à la fiche');
    }

    public function test_company_without_any_published_filing_is_late_only_once_older_than_18_months(): void
    {
        $old = Enricher::accountsFiling([], ['created_on' => '2019-04-01']);
        $young = Enricher::accountsFiling([], ['created_on' => '2025-09-01']);

        $this->assertSame([true, 'comptes non déposés : aucun dépôt publié depuis la création (2019-04-01) (signe possible de difficulté)'], [$old['retard'], $old['message']]);
        $this->assertSame([false, null], [$young['retard'], $young['message']]);
    }

    public function test_net_debt_comes_from_the_inpi_balance_sheet_when_the_account_is_configured(): void
    {
        config(['veille_entreprises.inpi.username' => 'guillaume@example.fr', 'veille_entreprises.inpi.password' => 'secret']);
        $this->fakeSources(inpiCells: [
            ['code' => 'DU', 'm1' => '000000000900000'], ['code' => 'DV', 'm1' => '000000000050000'],
            ['code' => 'CF', 'm1' => '000000000300000'], ['code' => 'CD', 'm1' => '000000000020000'],
        ]);
        $target = $this->target();

        app(Enricher::class)->run();

        // 900 000 + 50 000 de dettes − (300 000 + 20 000) de trésorerie.
        $this->assertSame(['montant' => 630_000, 'dettes_financieres' => 950_000, 'tresorerie' => 320_000, 'annee' => '2025', 'source' => 'inpi'],
            $target->refresh()->details['dette_nette']);
    }

    public function test_inpi_account_without_api_access_cuts_inpi_until_tomorrow_with_a_single_log_line(): void
    {
        config(['veille_entreprises.inpi.username' => 'guillaume@example.fr', 'veille_entreprises.inpi.password' => 'secret']);
        $this->fakeSources(inpiLogin: Http::response(['code' => '403', 'errorCode' => 'connection_type_not_allowed', 'message' => 'Accès impossible pour API'], 403));
        Log::spy();
        $first = $this->target();
        $second = $this->target('222222222');

        app(Enricher::class)->run();

        $this->assertSame(['ratios', 'ratios'], [$first->refresh()->details['dette_nette']['source'], $second->refresh()->details['dette_nette']['source']]);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_contains($request->url(), 'inpi.fr')));
        Log::shouldHaveReceived('warning')->once();
        Log::shouldNotHaveReceived('error');
        $this->assertFalse(app(Inpi::class)->enabled());

        $this->travelTo(now()->addDay()->startOfDay()->addMinute());
        $this->assertTrue(app(Inpi::class)->enabled(), 'Réessayé le lendemain');
    }

    public function test_net_debt_is_unknown_when_the_income_statement_is_confidential(): void
    {
        $this->accounts = [$this->exercise('2025-12-31', 0, 0, 'Partiellement confidentiel (RAPCAC)')];
        $this->fakeSources();
        $target = $this->target();

        app(Enricher::class)->run();

        $this->assertArrayNotHasKey('dette_nette', $target->refresh()->details, 'Sans CA public, la CAF est inconnue');
    }

    public function test_confidential_income_statement_falls_back_to_an_older_public_year_or_to_unknown(): void
    {
        $this->accounts = [
            $this->exercise('2025-12-31', 0, 0, 'Partiellement confidentiel (RAPCAC)'),
            $this->exercise('2024-12-31', 2800000, 310000, 'Public'),
        ];
        $this->fakeSources();
        $older = $this->target();

        app(Enricher::class)->run();

        $this->assertSame([310000, 'comptes_publies', '2024'], [$older->refresh()->ebe, $older->ebe_source, $older->accounts_year]);

        $this->accounts = [$this->exercise('2025-12-31', 0, 0, 'Partiellement confidentiel (RAPCAC)')];
        $unknown = $this->target('222222222');

        app(Enricher::class)->run();

        $this->assertSame([null, null, 'inconnu'], [$unknown->refresh()->ebe, $unknown->revenue, $unknown->ebe_source], 'Un 0 confidentiel n\'est pas un EBE nul');
    }

    public function test_ebe_older_than_three_years_is_kept_for_display_but_treated_as_unknown(): void
    {
        $this->accounts = [$this->exercise('2022-12-31', 1079000, 60000, 'Public')];
        $this->fakeSources();
        $target = $this->target();

        app(Enricher::class)->run();

        $this->assertSame([60000, 'comptes_anciens', '2022'], [$target->refresh()->ebe, $target->ebe_source, $target->accounts_year]);
        $this->assertTrue(Enricher::ebeUnknownOrEnough($target));
    }

    public function test_haiku_prompt_over_100k_tokens_is_priced_at_the_long_prompt_rate(): void
    {
        AgentRun::create(['agent' => 'rachats-annonces', 'model' => 'claude-haiku-5-5', 'input_tokens' => 50_000, 'output_tokens' => 1_000]);
        AgentRun::create(['agent' => 'rachats-annonces', 'model' => 'claude-haiku-5-5', 'input_tokens' => 200_000, 'output_tokens' => 1_000]);
        AgentRun::create(['agent' => 'chef', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0]);

        // 50 000 × 0,10 + 1 000 × 0,50, puis 200 000 × 0,50 + 1 000 × 2,50 (par million) ; le Chef ne compte pas.
        $this->assertEqualsWithDelta(0.005 + 0.0005 + 0.1 + 0.0025, app(Budget::class)->spentThisMonth(), 0.00001);
    }

    public function test_anonymous_listing_takes_its_figures_from_the_listing_without_any_call(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $target = AcquisitionTarget::create([
            'listing_key' => 'fusacq.com|v93529', 'name' => 'Fabricant de tapenades', 'type' => 'a_vendre', 'source' => 'annonce',
            'details' => ['annonce' => ['ca' => 3200000, 'ebe' => 420000]],
        ]);

        app(Enricher::class)->run();

        $this->assertSame([3200000, 420000, 'annonce'], [$target->refresh()->revenue, $target->ebe, $target->ebe_source]);
        Http::assertNothingSent();
    }

    private function target(string $siren = '111111111'): AcquisitionTarget
    {
        return AcquisitionTarget::create([
            'siren' => $siren, 'name' => 'CONSERVERIE DU VENTOUX', 'type' => 'difficulte', 'source' => 'bodacc',
            'sector' => 'agroalimentaire', 'naf' => '10.39B', 'department' => '84', 'zone' => 'prioritaire',
        ]);
    }

    private function fakeSources(array $inpiCells = [], mixed $inpiLogin = null): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'recherche-entreprises.api.gouv.fr/*' => fn (Request $request) => Http::response(['results' => [[
                'siren' => $request['q'], 'nom_complet' => 'CONSERVERIE DU VENTOUX', 'activite_principale' => '10.39B',
                'tranche_effectif_salarie' => '12', 'etat_administratif' => 'A', 'nature_juridique' => '5710',
                'siege' => ['departement' => '84', 'code_postal' => '84200', 'libelle_commune' => 'CARPENTRAS', 'adresse' => '1 ROUTE DU VENTOUX 84200 CARPENTRAS'],
                'dirigeants' => [
                    ['nom' => 'DUPONT', 'prenoms' => 'JEAN', 'annee_de_naissance' => '1958', 'qualite' => 'Président de SAS'],
                    ['denomination' => 'AUDIT SUD', 'qualite' => 'Commissaire aux comptes titulaire'],
                ],
            ]]]),
            'data.economie.gouv.fr/*' => fn () => Http::response(['results' => $this->accounts]),
            'bodacc-datadila.opendatasoft.com/*' => fn () => Http::response([
                ['id' => 'B1', 'dateparution' => '2019-03-04', 'familleavis' => 'collective', 'familleavis_lib' => 'Procédures collectives', 'registre' => ['111111111'],
                    'jugement' => json_encode(['nature' => 'Jugement arrêtant le plan de sauvegarde']), 'url_complete' => 'https://www.bodacc.fr/x'],
                ['id' => 'B2', 'dateparution' => $this->lastFiling, 'familleavis' => 'dpc', 'familleavis_lib' => 'Dépôts des comptes', 'registre' => ['111111111'],
                    'depot' => json_encode(['dateCloture' => '2024-12-31', 'typeDepot' => 'Comptes annuels et rapports'])],
                ['id' => 'B3', 'dateparution' => '2023-07-10', 'familleavis' => 'dpc', 'familleavis_lib' => 'Dépôts des comptes', 'registre' => ['111111111'],
                    'depot' => json_encode(['dateCloture' => '2022-12-31'])],
            ]),
            'registre-national-entreprises.inpi.fr/api/sso/login' => $inpiLogin ?? Http::response(['token' => 'jeton-inpi']),
            'registre-national-entreprises.inpi.fr/api/companies/*' => Http::response(['bilans' => [], 'bilansSaisis' => [
                ['confidentiality' => 'Public', 'deleted' => false, 'bilanSaisi' => ['bilan' => [
                    'identite' => ['dateClotureExercice' => '2025-12-31 '],
                    'detail' => ['pages' => [['numero' => 1, 'liasses' => $inpiCells]]],
                ]]],
            ]]),
        ]);
    }

    private function exercise(string $closing, int $revenue, int $ebe, string $confidentiality): array
    {
        return [
            'siren' => '111111111', 'date_cloture_exercice' => $closing, 'chiffre_d_affaires' => $revenue, 'ebe' => $ebe,
            'resultat_net' => 120000, 'marge_ebe' => $revenue ? round($ebe / $revenue * 100, 2) : 0, 'taux_d_endettement' => 45.0,
            'caf_sur_ca' => $revenue ? 10.0 : null, 'capacite_de_remboursement' => 2.5, 'confidentiality' => $confidentiality,
        ];
    }
}
