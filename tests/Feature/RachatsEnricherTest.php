<?php

namespace Tests\Feature;

use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Services\Rachats\Budget;
use App\Services\Rachats\Enricher;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Veille Rachat, étape 3 : EBE des comptes publiés (confidentiel lu comme inconnu), sinon de l'annonce,
 * procédures passées, site trouvé par recherche web puis page d'accueil analysée, budget IA respecté.
 */
class RachatsEnricherTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** Exercices renvoyés par le jeu ratios_inpi_bce. */
    private array $accounts = [];

    /** Réponse JSON du modèle pour la recherche du site. */
    private string $siteAnswer = '{"site": "https://www.conserverie-ventoux.fr/accueil"}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(7, 0));
        Sleep::fake();
        $this->accounts = [
            $this->exercise('2025-12-31', 3200000, 420000, 'Public'),
            $this->exercise('2024-12-31', 3000000, 380000, 'Public'),
        ];
    }

    public function test_enriches_a_company_with_published_ebe_past_procedures_and_website_signals(): void
    {
        $this->fakeSources();
        $target = $this->target();

        $report = app(Enricher::class)->run();

        $target->refresh();
        $this->assertSame([3200000, 420000, 'comptes_publies', '2025'], [$target->revenue, $target->ebe, $target->ebe_source, $target->accounts_year]);
        $this->assertSame('https://www.conserverie-ventoux.fr/', $target->website, 'Ramené à la page d\'accueil');
        $this->assertSame([['date' => '2019-03-04', 'jugement' => 'Jugement arrêtant le plan de sauvegarde', 'url' => 'https://www.bodacc.fr/x']], $target->details['procedures']);
        $site = $target->details['site'];
        $this->assertSame([true, false, ['facebook'], 2016], [$site['online_sales'], $site['pro_area'], $site['social'], $site['copyright_year']]);
        $this->assertSame(1958, $target->details['entreprise']['oldest_manager_birth_year']);
        $this->assertStringContainsString('CA 3 200 k€, EBE 420 k€ (comptes_publies 2025)', $report['enrichies'][0]);
        $this->assertNotNull($target->enriched_at);

        // 1 000 tokens en entrée et 200 en sortie au tarif de Sonnet, plus une recherche web.
        $this->assertEqualsWithDelta(0.002 + 0.002 + 0.01, app(Budget::class)->spentThisMonth(), 0.0001);

        $this->assertSame([], app(Enricher::class)->run()['enrichies'], 'Une cible n\'est enrichie qu\'une fois');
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
        $this->assertSame('https://www.conserverie-ventoux.fr/', $target->website, 'EBE traité comme inconnu : le site est cherché');
    }

    public function test_website_is_not_searched_when_a_recent_ebe_is_below_the_threshold(): void
    {
        $this->accounts = [$this->exercise('2023-12-31', 1453000, 150000, 'Public')];
        $this->fakeSources();
        $target = $this->target();

        app(Enricher::class)->run();

        $this->assertSame([150000, 'comptes_publies'], [$target->refresh()->ebe, $target->ebe_source], 'Exercice de moins de 3 ans : publié');
        $this->assertNull($target->website);
        $this->assertSame('non cherché (EBE sous le seuil)', $target->details['site']['statut']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'anthropic'));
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

    public function test_website_is_not_searched_once_the_monthly_budget_is_reached(): void
    {
        $this->fakeSources();
        AgentRun::create(['agent' => 'rachats-fiche', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 7_500_000, 'output_tokens' => 0]);
        $target = $this->target();

        app(Enricher::class)->run();

        $this->assertNull($target->refresh()->website);
        $this->assertSame('budget IA du mois atteint', $target->details['site']['statut']);
        $this->assertSame(420000, $target->ebe, 'Les sources gratuites passent quand même');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'anthropic'));
    }

    public function test_directory_page_is_never_kept_as_the_company_website(): void
    {
        $this->siteAnswer = '{"site": "https://www.societe.com/societe/conserverie-du-ventoux-111111111.html"}';
        $this->fakeSources();
        $target = $this->target();

        app(Enricher::class)->run();

        $this->assertNull($target->refresh()->website);
        $this->assertSame('aucun site trouvé', $target->details['site']['statut']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'societe.com'));
    }

    private function target(string $siren = '111111111'): AcquisitionTarget
    {
        return AcquisitionTarget::create([
            'siren' => $siren, 'name' => 'CONSERVERIE DU VENTOUX', 'type' => 'difficulte', 'source' => 'bodacc',
            'sector' => 'agroalimentaire', 'naf' => '10.39B', 'department' => '84', 'zone' => 'prioritaire',
        ]);
    }

    private function fakeSources(): void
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
            'bodacc-datadila.opendatasoft.com/*' => Http::response([
                ['id' => 'B1', 'dateparution' => '2019-03-04', 'familleavis' => 'collective', 'familleavis_lib' => 'Procédures collectives', 'registre' => ['111111111'],
                    'jugement' => json_encode(['nature' => 'Jugement arrêtant le plan de sauvegarde']), 'url_complete' => 'https://www.bodacc.fr/x'],
                ['id' => 'B2', 'dateparution' => '2025-06-01', 'familleavis' => 'dpc', 'familleavis_lib' => 'Dépôts des comptes', 'registre' => ['111111111']],
            ]),
            'api.anthropic.com/*' => fn () => Http::response([
                'content' => [
                    ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => ['query' => 'Conserverie du Ventoux Carpentras']],
                    ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => []],
                    ['type' => 'text', 'text' => $this->siteAnswer],
                ],
                'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
            ]),
            'www.conserverie-ventoux.fr/*' => Http::response('<html><head><meta name="generator" content="WordPress 5.2"></head><body>'
                .'<a href="/panier">Mon panier</a> <a href="https://www.facebook.com/ventoux">Facebook</a> <footer>© 2016 Conserverie</footer></body></html>'),
        ]);
    }

    private function exercise(string $closing, int $revenue, int $ebe, string $confidentiality): array
    {
        return [
            'siren' => '111111111', 'date_cloture_exercice' => $closing, 'chiffre_d_affaires' => $revenue, 'ebe' => $ebe,
            'resultat_net' => 120000, 'marge_ebe' => $revenue ? round($ebe / $revenue * 100, 2) : 0, 'taux_d_endettement' => 45.0,
            'confidentiality' => $confidentiality,
        ];
    }
}
