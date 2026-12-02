<?php

namespace Tests\Feature;

use App\Jobs\DigCompany;
use App\Models\AcquisitionTarget;
use App\Models\AgentRun;
use App\Models\Setting;
use App\Models\Task;
use App\Services\Rachats\Alerts;
use App\Services\Rachats\Budget;
use App\Services\Rachats\Collector;
use App\Services\Rachats\Passages;
use App\Services\Rachats\RachatsBot;
use App\Services\Rachats\Watchlist;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * Veille Rachat, étape 6 : bot Telegram « Lucan Rachats » réservé à Guillaume (webhook et secret propres),
 * boutons par cible, commandes, alertes immédiates, résumés et pause du budget.
 */
class RachatsBotTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const OWNER = 42;

    /** Numéros de cible déjà présents en colonne A de la Google Sheet. */
    private array $sheetRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(7, 45));
        Sleep::fake();
        config([
            'veille_entreprises.telegram.token' => 'rachats-token',
            'veille_entreprises.telegram.allowed_user_ids' => [self::OWNER],
            'assistant.telegram.token' => 'assistant-token',
            'assistant.telegram.webhook_secret' => 'secret-assistant',
            'veille_entreprises.surveillance' => ['842463663' => 'Apéro Team'],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
            'recherche-entreprises.api.gouv.fr/*' => fn (Request $request) => Http::response(['results' => match ($request['q']) {
                'tapenade' => [$this->company('111111111', 'TAPENADES DU VENTOUX'), $this->company('222222222', 'TAPENADE ET CIE')],
                '612680272' => [$this->company('612680272', 'COMOLIVE')],
                default => [],
            }]),
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'acces']),
            'sheets.googleapis.com/v4/spreadsheets/feuille-1/values/*' => fn () => Http::response(['values' => $this->sheetRows]),
            'sheets.googleapis.com/*' => Http::response([]),
        ]);
    }

    public function test_webhook_has_its_own_secret_and_answers_only_guillaume(): void
    {
        $this->update(['message' => $this->message('/budget')], 'secret-assistant')->assertForbidden();
        $this->update(['message' => $this->message('/budget', from: 7)])->assertOk();
        $this->assertSame([], $this->sent(), 'un autre compte est ignoré en silence');

        $this->update(['message' => $this->message('/budget')])->assertOk();
        $this->update(['message' => $this->message('/criteres')])->assertOk();

        $this->assertStringContainsString('0,00 $ dépensés sur 15,00 $', $this->sent()[0]['text']);
        $this->assertStringContainsString('EBE minimum : 200 k€', $this->sent()[1]['text']);
        $this->assertSame(self::OWNER, $this->sent()[0]['chat_id']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'assistant-token'));
    }

    public function test_study_button_records_the_decision_creates_a_chef_task_and_updates_the_sheet_status(): void
    {
        $target = $this->target(['name' => 'COMOLIVE', 'score' => 79]);
        $this->connectSheet([['999'], [(string) $target->id]]);

        $this->update(['callback_query' => $this->click("r:{$target->id}:etudier")])->assertOk();

        $target->refresh();
        $this->assertSame(['a_etudier', 'Étudier'], [$target->status, $target->details['decision']['choix']]);
        $task = Task::sole();
        $this->assertSame("Étudier la reprise de COMOLIVE (cible #{$target->id})", $task->title);
        $this->assertSame('2026-12-03', $task->due_at->toDateString());
        $this->assertStringContainsString("Tâche #{$task->id} créée dans le Chef", $this->sent()[0]['text']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/botrachats-token/editMessageReplyMarkup') && $request['message_id'] === 77);
        // Ligne 3 de la Sheet, colonne « Statut » (AD) seulement : les notes de Guillaume ne sont pas touchées.
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'values:batchUpdate')
            && $request['data'] === [['range' => "'Veille entreprises'!AD3", 'values' => [['À étudier']]]]);
    }

    public function test_not_interested_asks_for_a_reason_and_follow_adds_the_company_to_the_watchlist(): void
    {
        $dismissed = $this->target(['name' => 'PELISSIER', 'siren' => '333333333']);
        $followed = $this->target(['name' => 'TERRE & MER', 'siren' => '342790771']);

        $this->update(['callback_query' => $this->click("r:{$dismissed->id}:non")]);
        $this->update(['message' => $this->message('Trop petite, marché local')]);
        $this->update(['callback_query' => $this->click("r:{$followed->id}:suivre")]);

        $this->assertSame(['ecarte', 'Pas intéressé', 'Trop petite, marché local'], [$dismissed->refresh()->status, ...array_values(array_intersect_key($dismissed->details['decision'], ['choix' => 1, 'raison' => 1]))]);
        $this->assertSame('suivi', $followed->refresh()->status);
        $this->assertTrue(app(Watchlist::class)->has('342790771'));
        $this->assertSame([
            'Écartée : PELISSIER. Pourquoi ? Une phrase suffit (facultatif, elle guidera les prochaines notes).',
            'Raison notée pour PELISSIER.',
            'Suivie : TERRE &amp; MER, ajoutée à la liste de surveillance.',
        ], array_column($this->sent(), 'text'));
    }

    public function test_fouiller_by_name_offers_a_choice_and_a_siren_is_dug_directly(): void
    {
        Queue::fake();

        $this->update(['message' => $this->message('/fouiller tapenade')]);
        $choice = $this->sent()[0];
        $this->assertSame('Plusieurs sociétés pour « tapenade » : laquelle fouiller ?', $choice['text']);
        $this->assertSame(['rf:111111111', 'rf:222222222'], array_column(array_merge(...$choice['reply_markup']['inline_keyboard']), 'callback_data'));
        Queue::assertNothingPushed();

        $this->update(['callback_query' => $this->click('rf:222222222')]);
        $this->update(['message' => $this->message('/fouiller 612 680 272')]);

        Queue::assertPushed(DigCompany::class, 2);
        Queue::assertPushed(DigCompany::class, fn (DigCompany $job) => $job->siren === '222222222' && $job->targetId === null);
        Queue::assertPushed(DigCompany::class, fn (DigCompany $job) => $job->siren === '612680272');
        $this->assertStringStartsWith('🔎 Fouille de 612680272 lancée', $this->sent()[2]['text']);
    }

    public function test_surveiller_adds_a_company_once(): void
    {
        $this->update(['message' => $this->message('/surveiller 612680272')]);
        $this->update(['message' => $this->message('/surveiller 612680272')]);

        $this->assertSame(['842463663' => 'Apéro Team', '612680272' => 'COMOLIVE'], app(Watchlist::class)->all());
        $this->assertSame([
            '👁 COMOLIVE (612680272) ajoutée à la liste de surveillance : alerte à chaque publication BODACC.',
            'COMOLIVE (612680272) est déjà surveillée.',
        ], array_column($this->sent(), 'text'));
    }

    public function test_daily_summary_lists_the_top_five_collective_proceedings_of_the_day(): void
    {
        foreach ([55, 81, 62, 70, 49, 90] as $i => $score) {
            $this->target(['name' => "SOCIETE {$score}", 'siren' => "10000000{$i}", 'score' => $score]);
        }
        $this->target(['name' => 'ANNONCE', 'siren' => '200000000', 'type' => 'a_vendre', 'score' => 95]);
        $this->target(['name' => 'ANCIENNE', 'siren' => '300000000', 'score' => 99, 'scored_at' => now()->subDays(3)]);
        $this->target(['name' => 'ÉCARTÉE', 'siren' => '400000000', 'score' => 98, 'status' => 'ecarte']);

        $this->artisan('rachats:resume')->expectsOutputToContain('5 cible(s)')->assertSuccessful();
        $this->artisan('rachats:resume', ['--hebdo' => true])->assertSuccessful();

        [$daily, $weekly] = $this->sent();
        $this->assertSame(['90', '81', '70', '62', '55'], array_map(fn ($line) => str($line)->between('<b>', '</b>')->value(), array_slice(explode("\n", $daily['text']), 1, 5)));
        $this->assertStringContainsString('<b>90</b> · #6 SOCIETE 90 — Agroalimentaire — EBE 288 k€ (2025) — finançable oui — IA 7/10', $daily['text']);
        $this->assertStringContainsString('(top 5 sur 6)', $daily['text']);
        $this->assertStringEndsWith('+ 1 autre(s) : /rachats', $daily['text']);
        $this->assertCount(5, $daily['reply_markup']['inline_keyboard']);
        $this->assertStringContainsString('<b>95</b> · #7 ANNONCE', $weekly['text']);
        $this->assertStringEndsWith('<i>Veille passée 0 jours sur 7, 0 erreur(s).</i>', $weekly['text']);
    }

    public function test_daily_summary_is_not_sent_without_new_target_but_monday_summary_always_carries_the_week_state(): void
    {
        $passages = app(Passages::class);
        foreach ([[6, 0], [5, 2], [3, 0], [3, 1], [1, 0]] as [$daysAgo, $errors]) {
            $this->travelTo(now()->setDate(2026, 12, 7)->subDays($daysAgo)->setTime(6, 40));
            $passages->succeeded($errors, 0.2);
        }
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(6, 40));
        $passages->succeeded(5, 0.2); // il y a 8 jours : hors de la semaine
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(8, 0));

        $this->artisan('rachats:resume')->expectsOutputToContain('aucune nouvelle cible, rien envoyé')->assertSuccessful();
        $this->assertSame([], $this->sent());

        $this->artisan('rachats:resume', ['--hebdo' => true])->assertSuccessful();
        $this->assertSame("<b>Annonces de cession de la semaine</b>\nAucune nouvelle cible retenue.\n\n<i>Veille passée 4 jours sur 7, 3 erreur(s).</i>", $this->sent()[0]['text']);
    }

    public function test_a_failed_daily_run_and_a_missing_run_are_announced_at_once(): void
    {
        $this->mock(Collector::class)->shouldReceive('run')->andThrow(new RuntimeException('BODACC injoignable'));

        try {
            $this->artisan('rachats:veille')->run();
            $this->fail('le passage aurait dû échouer');
        } catch (RuntimeException $e) {
            $this->assertSame('BODACC injoignable', $e->getMessage());
        }
        $this->assertSame('🛑 <b>La veille Rachat a échoué</b> : BODACC injoignable', $this->sent()[0]['text']);

        // Contrôle de 08:30 : un échec compte comme une trace (déjà signalé) ; le lendemain sans passage, alerte.
        $this->artisan('rachats:controle')->expectsOutputToContain('Veille passée aujourd\'hui.')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('rachats:controle')->expectsOutputToContain('alerte envoyée')->assertSuccessful();
        $this->assertCount(2, $this->sent());
        $this->assertStringStartsWith("🛑 <b>La veille Rachat n'a pas tourné ce matin</b>", $this->sent()[1]['text']);
    }

    public function test_offer_deadline_and_dig_alerts_are_sent_once_and_only_above_their_thresholds(): void
    {
        $alerts = app(Alerts::class);
        $urgent = $this->target(['name' => 'URGENTE', 'score' => 72]);
        $low = $this->target(['name' => 'MOYENNE', 'siren' => '111111111', 'score' => 69]);
        $dug = $this->target(['name' => 'FOUILLÉE', 'siren' => '222222222', 'zone' => 'prioritaire', 'details' => ['fouille' => ['fourchette' => ['bas' => 250_000, 'haut' => 400_000]]]]);
        $far = $this->target(['name' => 'LOINTAINE', 'siren' => '333333333', 'zone' => 'secondaire', 'details' => ['fouille' => ['fourchette' => ['bas' => 250_000, 'haut' => 400_000]]]]);

        $alerts->scored($urgent);
        $alerts->scored($urgent->refresh());
        $alerts->scored($low);
        $alerts->dug($dug);
        $alerts->dug($dug->refresh());
        $alerts->dug($far);

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertStringStartsWith('<b>🔥 Offre de reprise avant le 15/12/2026</b>', $sent[0]['text']);
        $this->assertStringStartsWith("<b>💎 Fouille : EBE estimé d'au moins 250 k€</b>", $sent[1]['text']);
        $this->assertSame("r:{$urgent->id}:etudier", $sent[0]['reply_markup']['inline_keyboard'][0][0]['callback_data']);
    }

    public function test_budget_warning_at_eighty_percent_is_sent_once_a_month(): void
    {
        config(['veille_entreprises.max_usd_par_mois' => 1]);
        $budget = app(Budget::class);
        // Haiku au tarif long prompt : 1,5 M de tokens × 0,50 $ = 0,75 $, sous 80 %.
        AgentRun::create(['agent' => 'rachats-tri', 'model' => 'claude-haiku-5-5', 'input_tokens' => 1_500_000, 'output_tokens' => 0]);
        $this->assertTrue($budget->allows(0.01));
        $this->assertSame([], $this->sent());

        AgentRun::create(['agent' => 'rachats-tri', 'model' => 'claude-haiku-5-5', 'input_tokens' => 200_000, 'output_tokens' => 0]);
        $this->assertTrue($budget->allows(0.01));
        $this->assertTrue($budget->allows(0.01));

        $this->assertCount(1, $this->sent());
        $this->assertSame('⚠️ <b>Budget IA de la veille Rachat à 85 %</b> : 0,85 $ dépensés sur 1,00 $ ce mois-ci. Pause automatique à 100 %.', $this->sent()[0]['text']);
    }

    public function test_budget_pause_is_announced_once_a_month(): void
    {
        config(['veille_entreprises.max_usd_par_mois' => 0]);
        $budget = app(Budget::class);

        $this->assertFalse($budget->allows(0.01));
        $this->assertFalse($budget->allows(0.01));

        $this->assertCount(1, $this->sent());
        $this->assertStringStartsWith('⏸ <b>Veille Rachat en pause</b> : 0,00 $ dépensés sur 0,00 $', $this->sent()[0]['text']);
    }

    private function update(array $update, ?string $secret = null): TestResponse
    {
        return $this->postJson('/telegram/rachats', ['update_id' => 1, ...$update],
            ['X-Telegram-Bot-Api-Secret-Token' => $secret ?? app(RachatsBot::class)->webhookSecret()]);
    }

    private function message(string $text, int $from = self::OWNER): array
    {
        return ['message_id' => 5, 'text' => $text, 'from' => ['id' => $from], 'chat' => ['id' => $from], 'date' => time()];
    }

    private function click(string $data): array
    {
        return ['id' => 'cb1', 'data' => $data, 'from' => ['id' => self::OWNER], 'message' => ['message_id' => 77, 'chat' => ['id' => self::OWNER]]];
    }

    /** @return list<array<string, mixed>> messages envoyés par le bot Lucan Rachats */
    private function sent(): array
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/botrachats-token/sendMessage'))
            ->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    private function connectSheet(array $rows): void
    {
        config(['services.google_sheets.client_id' => 'client', 'services.google_sheets.client_secret' => 'secret']);
        Setting::put('rachats.google.refresh_token', Crypt::encryptString('jeton'));
        Setting::put('rachats.google.sheet_id', 'feuille-1');
        Cache::forget('rachats:google:access_token');
        $this->sheetRows = $rows;
    }

    private function company(string $siren, string $name): array
    {
        return ['siren' => $siren, 'nom_complet' => $name, 'activite_principale' => '10.39B', 'etat_administratif' => 'A', 'siege' => ['departement' => '84']];
    }

    private function target(array $attributes): AcquisitionTarget
    {
        return AcquisitionTarget::create($attributes + [
            'siren' => '612680272', 'type' => 'difficulte', 'source' => 'bodacc', 'sector' => 'agroalimentaire', 'department' => '84', 'zone' => 'prioritaire',
            'status' => 'nouveau', 'ebe' => 287_954, 'ebe_source' => 'comptes_publies', 'accounts_year' => '2025', 'scored_at' => now(),
            'details' => ['fiche' => ['financement' => ['finançable' => 'oui'], 'potentiel_ia' => 7, 'resume' => 'Olives de Provence.', 'date_limite_offre' => '2026-12-15']],
        ]);
    }
}
