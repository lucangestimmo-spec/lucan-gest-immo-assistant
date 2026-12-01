<?php

namespace Tests\Feature;

use App\Models\AcquisitionSignal;
use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Models\Setting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Chaîne rachats:veille en simulation : tout est fait puis annulé ; les fiches, les notes et le coût IA
 * sont relevés avant l'annulation dans un rapport JSON.
 */
class RachatsVeilleCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_simulation_writes_cards_and_ai_cost_to_a_report_and_saves_nothing(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(6, 30));
        Storage::fake();
        // Sheet autorisée : en simulation, rien ne doit pourtant y partir (aucun appel Google n'est simulé).
        config(['services.google_sheets.client_id' => 'client', 'services.google_sheets.client_secret' => 'secret']);
        Setting::put('rachats.google.refresh_token', Crypt::encryptString('jeton'));
        Http::preventStrayRequests();
        Http::fake([
            'www.aspaj.fr/*' => Http::response('<?xml version="1.0"?><rss version="2.0"><channel>'
                .'<item><title>PLAN DE CESSION – BISCUITERIE – AVIGNON (84)</title><link>https://www.aspaj.fr/annonce/biscuiterie/</link></item></channel></rss>'),
            'api.anthropic.com/*' => fn (Request $request) => Http::response([
                'content' => [['type' => 'text', 'text' => json_encode($request['model'] === 'claude-haiku-5-5'
                    ? ['pertinent' => true, 'secteur' => 'agroalimentaire', 'departement' => '84', 'raison' => 'Biscuiterie']
                    : ['sous_secteur' => 'biscuiterie', 'murs' => 'inconnu', 'potentiel_ia' => 7, 'pistes_ia' => ['vente en ligne', 'marketplaces', 'marketing'], 'qualite' => 5, 'murs_synergies' => 3, 'resume' => 'Biscuiterie en plan de cession.'])]],
                'usage' => ['input_tokens' => 10_000, 'output_tokens' => 1_000],
            ]),
        ]);

        $this->artisan('rachats:veille', ['--source' => ['aspaj'], '--simulation' => true])
            ->expectsOutputToContain('Coût IA de ce passage : 0,0315 $')
            ->assertSuccessful();

        $files = Storage::files('rachats');
        $this->assertSame(['rachats/veille-20261201-063000-simulation.json'], $files);
        $report = json_decode(Storage::get($files[0]), true);
        // Haiku : 10 000 × 0,10 + 1 000 × 0,50 par million = 0,0015 ; Sonnet : 10 000 × 2 + 1 000 × 10 = 0,03 ; total 0,0315.
        $this->assertSame(['rachats-tri' => 1, 'rachats-fiche' => 1], $report['appels_ia']);
        $this->assertSame('PLAN DE CESSION – BISCUITERIE – AVIGNON (84)', $report['cibles'][0]['nom']);
        $this->assertSame(['biscuiterie', 7], [$report['cibles'][0]['fiche']['sous_secteur'], $report['cibles'][0]['fiche']['potentiel_ia']]);
        $this->assertNotNull($report['cibles'][0]['score']);

        $this->assertSame([0, 0, 0], [AcquisitionTarget::count(), AcquisitionSignal::count(), AgentRun::count()]);
    }
}
