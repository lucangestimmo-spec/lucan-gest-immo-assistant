<?php

namespace Tests\Feature;

use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Services\Rachats\Triage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tri de la veille Rachat : filtre sans IA (un prix estimé n'écarte jamais), petit modèle, puis site internet
 * cherché pour les seules cibles gardées et qualifié par ses mentions légales (officiel ou marque probable).
 */
class RachatsTriageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private array $answer = ['pertinent' => true, 'secteur' => 'agroalimentaire', 'departement' => null, 'raison' => 'Fabricant de pâtes bio'];

    private string $site = 'https://www.coquelicot-provence.fr/';

    private string $legalPage = '<p>Éditeur : Ateliers Bio de Provence, SAS au capital de 100 000 €, RCS Avignon 448 199 877 00015</p>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(7, 0));
    }

    public function test_estimated_price_never_discards_ateliers_bio_de_provence(): void
    {
        $this->fakeClaude();
        $target = $this->atelierBio();

        $report = app(Triage::class)->run();

        // EBE 564 544 € × 5 − dette nette 1 095 100 € = 1 727 620 € de prix estimé ; dette possible
        // 1 497 010 − 1 095 100 = 401 910 € ; apport 1 325 710 € : « non », mais estimé, donc gardée.
        $this->assertSame('nouveau', $target->refresh()->status);
        $this->assertNotNull($target->triaged_at);
        $this->assertStringContainsString('gardée', $report['gardees'][0]);
    }

    public function test_known_ebe_below_threshold_or_asked_price_out_of_reach_is_discarded_without_ai(): void
    {
        $this->fakeClaude();
        $low = $this->target(['ebe' => 150_000]);
        $expensive = $this->target(['ebe' => 420_000, 'details' => ['annonce' => ['prix' => 2_600_000]]], '333333333');

        $report = app(Triage::class)->run();

        $this->assertSame(['ecarte', 'filtre', 'EBE connu sous 200 k€'], [$low->refresh()->status, $low->details['tri']['par'], $low->details['tri']['raison']]);
        $this->assertSame('prix hors capacité de financement', $expensive->refresh()->details['tri']['raison']);
        $this->assertCount(2, $report['ecartees']);
        Http::assertNothingSent();
    }

    public function test_other_sector_with_last_known_ebe_under_100k_is_discarded_even_when_old_but_not_agrifood(): void
    {
        $this->fakeClaude();
        $pelissier = $this->target(['name' => 'PELISSIER', 'sector' => 'autre', 'naf' => '38.31Z', 'revenue' => 1_453_428, 'ebe' => 81_292, 'ebe_source' => 'comptes_anciens', 'accounts_year' => '2022'], '443712906');
        $urban = $this->target(['name' => 'URBAN SECURIS SERVICES', 'sector' => 'autre', 'naf' => '80.10Z', 'revenue' => 1_079_336, 'ebe' => 59_614, 'ebe_source' => 'comptes_anciens', 'accounts_year' => '2023'], '828241596');
        $bakery = $this->target(['name' => 'BOULANGERIE DU COMTAT', 'revenue' => 1_453_428, 'ebe' => 81_292, 'ebe_source' => 'comptes_anciens', 'accounts_year' => '2022'], '222222222');

        app(Triage::class)->run();

        $this->assertSame(['ecarte', 'filtre', 'secteur autre : dernier EBE connu sous 100 k€'], [$pelissier->refresh()->status, $pelissier->details['tri']['par'], $pelissier->details['tri']['raison']]);
        $this->assertSame(['ecarte', 'secteur autre : dernier EBE connu sous 100 k€'], [$urban->refresh()->status, $urban->details['tri']['raison']]);
        $this->assertSame('nouveau', $bakery->refresh()->status, 'Agroalimentaire : un EBE ancien reste traité comme inconnu');
    }

    public function test_company_that_is_not_for_sale_is_never_analysed_automatically(): void
    {
        $this->fakeClaude();
        $onDemand = $this->target(['type' => 'demande', 'source' => 'demande']);

        app(Triage::class)->run();

        $this->assertNull($onDemand->refresh()->triaged_at);
        Http::assertNothingSent();
    }

    public function test_irrelevant_target_is_discarded_by_the_small_model_and_no_website_is_searched(): void
    {
        $this->answer = ['pertinent' => false, 'secteur' => 'autre', 'raison' => 'Holding sans activité'];
        $this->fakeClaude();
        $target = $this->target();

        app(Triage::class)->run();

        $this->assertSame(['ecarte', 'tri', 'Holding sans activité'], [$target->refresh()->status, $target->details['tri']['par'], $target->details['tri']['raison']]);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['model'] === 'claude-haiku-5-5' && $request['max_tokens'] === 2000);
    }

    public function test_kept_target_website_is_official_when_the_legal_notice_cites_the_siren(): void
    {
        $this->fakeClaude();
        $target = $this->atelierBio();

        app(Triage::class)->run();

        $target->refresh();
        $this->assertSame('https://www.coquelicot-provence.fr/', $target->website);
        $site = $target->details['site'];
        $this->assertSame(['officiel', 'le SIREN cité dans les mentions légales', 'https://www.coquelicot-provence.fr/mentions-legales'], [$site['statut'], $site['raison'], $site['mentions_url']]);
        $this->assertSame([false, ['instagram']], [$site['online_sales'], $site['social']]);
    }

    public function test_website_without_siren_or_company_name_in_its_legal_notice_is_a_probable_brand(): void
    {
        $this->legalPage = '<p>Éditeur : Crespo SAS, RCS Marseille 123 456 789</p>';
        $this->fakeClaude();
        $target = $this->atelierBio();

        app(Triage::class)->run();

        $site = $target->refresh()->details['site'];
        $this->assertSame(['marque probable', 'ni SIREN ni raison sociale dans les mentions légales'], [$site['statut'], $site['raison']]);
        $this->assertSame('https://www.coquelicot-provence.fr/', $target->website, 'Gardé, avec la mention « marque probable »');
    }

    public function test_directory_page_is_never_kept_and_budget_suspends_the_triage(): void
    {
        $this->site = 'https://www.societe.com/societe/ateliers-bio-448199877.html';
        $this->fakeClaude();
        $target = $this->atelierBio();

        app(Triage::class)->run();

        $this->assertNull($target->refresh()->website);
        $this->assertSame('aucun site trouvé', $target->details['site']['statut']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'societe.com'));

        AgentRun::create(['agent' => 'rachats-fiche', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 7_500_000, 'output_tokens' => 0]);
        $waiting = $this->target([], '444444444');

        $this->assertSame(['budget IA du mois atteint : tri suspendu'], app(Triage::class)->run()['erreurs']);
        $this->assertNull($waiting->refresh()->triaged_at);
    }

    public function test_anonymous_listing_takes_sector_and_department_from_the_model_and_respects_the_zone_rule(): void
    {
        $this->answer = ['pertinent' => true, 'secteur' => 'autre', 'departement' => '59', 'raison' => 'Logiciel B2B'];
        $this->fakeClaude();
        $listing = AcquisitionTarget::create([
            'listing_key' => 'fusacq.com|v1', 'name' => 'Éditeur de logiciels', 'type' => 'a_vendre', 'source' => 'annonce',
            'ebe' => 300_000, 'ebe_source' => 'annonce', 'enriched_at' => now(), 'details' => ['annonce' => ['region' => 'Nord']],
        ]);

        app(Triage::class)->run();

        $this->assertSame(['ecarte', 'autre', '59', 'hors_zone', 'hors zone'], [$listing->refresh()->status, $listing->sector, $listing->department, $listing->zone, $listing->details['tri']['raison']]);
    }

    public function test_listing_without_ebe_and_with_revenue_under_one_million_is_discarded_before_the_triage(): void
    {
        $this->fakeClaude();
        $small = $this->listing('fusacq.com|petite', ['revenue' => 650_000]);
        $big = $this->listing('fusacq.com|grosse', ['revenue' => 1_200_000]);
        $unknown = $this->listing('fusacq.com|inconnue', ['revenue' => null]);

        app(Triage::class)->run();

        $this->assertSame(['ecarte', 'filtre', 'annonce sans EBE, CA sous 1 M€'], [$small->refresh()->status, $small->details['tri']['par'], $small->details['tri']['raison']]);
        $this->assertSame(['nouveau', 'nouveau'], [$big->refresh()->status, $unknown->refresh()->status], 'CA au seuil ou inconnu : passe au tri');
        Http::assertSentCount(2); // deux tris, aucun pour la petite annonce
    }

    public function test_website_is_searched_only_in_agrifood_leisure_or_other_sector_with_ebe_at_threshold_and_never_without_siren(): void
    {
        $this->answer = ['pertinent' => true, 'secteur' => 'agroalimentaire', 'departement' => '84', 'raison' => 'Gardée'];
        $this->fakeClaude();
        $leisure = $this->target(['sector' => 'loisirs', 'ebe' => null, 'ebe_source' => 'inconnu'], '222222222');
        $otherRich = $this->target(['sector' => 'autre', 'ebe' => 250_000], '333333333');
        $otherUnknown = $this->target(['sector' => 'autre', 'ebe' => null, 'ebe_source' => 'inconnu'], '444444444');
        $otherOld = $this->target(['sector' => 'autre', 'ebe' => 150_000, 'ebe_source' => 'comptes_anciens', 'accounts_year' => '2021'], '555555555');
        $anonymous = $this->listing('fusacq.com|anonyme', ['revenue' => 3_000_000]);

        app(Triage::class)->run();

        $this->assertNotNull($leisure->refresh()->website);
        $this->assertNotNull($otherRich->refresh()->website);
        $this->assertSame([null, 'non cherché (secteur « autre » sans EBE connu au seuil)'], [$otherUnknown->refresh()->website, $otherUnknown->details['site']['statut']]);
        $this->assertSame([null, 'nouveau'], [$otherOld->refresh()->website, $otherOld->status], 'EBE connu sous 200 k€ : gardée, site non cherché');
        $this->assertSame(['nouveau', null], [$anonymous->refresh()->status, $anonymous->website]);
        $this->assertSame(2, AgentRun::where('agent', 'rachats-site')->count(), 'site cherché pour les loisirs et le secteur « autre » à 250 k€ seulement');
    }

    private function listing(string $key, array $attributes): AcquisitionTarget
    {
        return AcquisitionTarget::create($attributes + [
            'listing_key' => $key, 'name' => 'Annonce '.$key, 'type' => 'a_vendre', 'source' => 'annonce', 'department' => '84', 'zone' => 'prioritaire',
            'ebe' => null, 'ebe_source' => 'inconnu', 'enriched_at' => now(), 'details' => ['annonce' => ['titre' => $key]],
        ]);
    }

    private function atelierBio(): AcquisitionTarget
    {
        return $this->target([
            'name' => 'ATELIERS BIO DE PROVENCE', 'naf' => '10.73Z', 'revenue' => 7_087_821, 'ebe' => 564_544,
            'details' => [
                'entreprise' => ['siren' => '448199877', 'name' => 'ATELIERS BIO DE PROVENCE', 'naf' => '10.73Z', 'city' => 'CARPENTRAS'],
                'dette_nette' => ['montant' => 1_095_100, 'dettes_financieres' => 1_095_100, 'tresorerie' => null, 'annee' => '2025', 'source' => 'ratios'],
            ],
        ], '448199877');
    }

    private function target(array $attributes = [], string $siren = '111111111'): AcquisitionTarget
    {
        return AcquisitionTarget::create($attributes + [
            'siren' => $siren, 'name' => 'CONSERVERIE DU VENTOUX', 'type' => 'a_vendre', 'source' => 'bodacc', 'sector' => 'agroalimentaire',
            'naf' => '10.39B', 'department' => '84', 'zone' => 'prioritaire', 'revenue' => 3_200_000, 'ebe' => 420_000,
            'ebe_source' => 'comptes_publies', 'accounts_year' => '2025', 'enriched_at' => now(),
            'details' => ['entreprise' => ['siren' => $siren, 'name' => 'CONSERVERIE DU VENTOUX', 'naf' => '10.39B', 'city' => 'CARPENTRAS']],
        ]);
    }

    private function fakeClaude(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/*' => fn (Request $request) => Http::response([
                'content' => [['type' => 'text', 'text' => json_encode($request['model'] === 'claude-haiku-5-5' ? $this->answer : ['site' => $this->site])]],
                'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
            ]),
            'www.coquelicot-provence.fr/mentions-legales' => fn () => Http::response('<html><body>'.$this->legalPage.'</body></html>'),
            'www.coquelicot-provence.fr/*' => Http::response('<html><body><a href="https://www.instagram.com/coquelicot">Instagram</a>'
                .'<footer><a href="/mentions-legales">Mentions légales</a></footer></body></html>'),
        ]);
    }
}
