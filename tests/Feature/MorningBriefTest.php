<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\MacSnapshot;
use App\Models\MailMessage;
use App\Models\Setting;
use App\Models\Task;
use App\Services\Reports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Brief du matin (docs/briefs/reponse.md) : six sections, absentes si vides ; chaque source
 * isolée, une source en panne donne un avertissement ; « la nuit » depuis le brief précédent.
 */
class MorningBriefTest extends TestCase
{
    use RefreshDatabase;

    /** Champs de la réponse pro remplacés, lus à chaque appel du faux Lucan Finance. */
    private array $pro = [];

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('fr');
        config([
            'assistant.lucan_finance.url' => 'https://finance.test/api/v1',
            'assistant.lucan_finance.tokens' => ['pro' => 'jeton-pro', 'foyer' => 'jeton-foyer'],
        ]);
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(7, 30));
    }

    public function test_full_brief_numbers_and_orders_the_sections(): void
    {
        $this->fakeFinance();
        $this->snapshot(now()->subMinutes(10));
        Task::create(['title' => 'Appeler le notaire', 'due_at' => now()->setTime(10, 0), 'has_time' => true]);
        Task::create(['title' => 'Relancer l\'assureur', 'due_at' => now()->subDays(2)->setTime(9, 0)]);
        Task::create(['title' => 'Signer le bail', 'status' => 'bloquee']);
        MailMessage::forceCreate($this->mail('propose'));

        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringStartsWith('<b>Brief du lundi 30 novembre</b>', $brief);
        $this->assertStringContainsString("<b>1. Tâches</b>\nAujourd'hui\n• #1 Appeler le notaire — lun. 30/11 10h00\nEn retard\n• #2 Relancer l&#039;assureur (J+2)\nBloquées\n• #3 Signer le bail", $brief);
        $this->assertStringContainsString("<b>2. À payer</b>\n• EDF : 84,20 € le 03/12 (prélèvement)\n⚠️ Prêt CIC n° 99 : 400,00 € le 05/10 (Lucan Horizon) : prélèvement non trouvé\n• Prêt CIC n° 1234 : 1 245,30 € le 05/12 (Lucan Horizon)", $brief);
        $this->assertStringContainsString("<b>3. Obligations et garanties à 30 jours</b>\n⚠️ Attestation d&#039;assurance (CIC n° 99, Lucan Horizon) : en retard depuis le 01/11\n• Comptes annuels (CIC n° 1234, Lucan Horizon) : avant le 31/12\n• Garantie Lave-linge (Darty) : fin le 20/12", $brief);
        $this->assertStringContainsString("<b>4. En attente de ta part</b>\n• Mails à décider : 1 (/mails)\n• Factures pro à valider : 2\n• Finance : 3 factures à vérifier\n• Finance (Foyer) : 12 opérations à catégoriser", $brief);
        $this->assertStringContainsString("<b>5. La nuit</b>\n• Bugs : Lucan Finance 2, dont 1 critique\n• Sauvegarde Lucan Finance : OK à 03:00", $brief);
        $this->assertStringContainsString("<b>6. Trésorerie</b>\n• Lucan Horizon : 18 420 € (placé 30 000 €, relevé du 26/11) ⚠️ sous le seuil de 20 000 €\n• Foyer — Compte joint : 5 200 € (relevé du 25/11)\n• Foyer — Compte Guillaume : 2 700 € (relevé du 27/11)\nTotal pro : 18 420 € · Foyer : 7 900 €", $brief);
        $this->assertStringNotContainsString('⚠️ Mac', $brief);
        $this->assertStringNotContainsString('injoignable', $brief);
        // Garantie au-delà de 30 jours et facture au-delà de 7 jours : absentes.
        $this->assertStringNotContainsString('Téléviseur', $brief);
        $this->assertStringNotContainsString('Orange', $brief);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer jeton-pro') && str_contains($r->url(), 'prets_jours=7&obligations_jours=30'));
    }

    public function test_empty_sections_are_left_out(): void
    {
        $this->fakeFinance(['echeances' => [], 'obligations' => [], 'a_traiter' => []]);
        $this->snapshot(now()->subMinutes(10), ['a_payer' => [], 'garanties' => [], 'a_valider' => [], 'bugs' => []]);

        $brief = app(Reports::class)->dailyBrief();

        foreach (['1. Tâches', '2. À payer', '3. Obligations'] as $title) {
            $this->assertStringNotContainsString($title, $brief);
        }
        $this->assertStringContainsString('<b>5. La nuit</b>', $brief);
        $this->assertStringContainsString('<b>6. Trésorerie</b>', $brief);
    }

    public function test_nothing_to_report_sends_a_single_line(): void
    {
        // Jeton Foyer seul (pas de ligne de sauvegarde), rien à afficher nulle part.
        config(['assistant.lucan_finance.tokens.pro' => null]);
        Http::fake(['finance.test/*' => Http::response(['organisation' => ['type' => 'foyer'], 'echeances' => [], 'obligations' => [], 'tresorerie' => [], 'a_traiter' => [], 'sauvegarde' => null])]);
        $this->snapshot(now()->subMinutes(10), ['a_payer' => [], 'garanties' => [], 'a_valider' => [], 'bugs' => []]);

        $this->assertSame('Rien à signaler ce matin.', app(Reports::class)->dailyBrief());
    }

    public function test_finance_down_still_sends_the_brief_with_a_warning(): void
    {
        Sleep::fake();
        Http::fake(['finance.test/*' => Http::response('panne', 500)]);
        $this->snapshot(now()->subMinutes(10));
        Task::create(['title' => 'Appeler le notaire', 'due_at' => now()->setTime(10, 0), 'has_time' => true]);

        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringContainsString('#1 Appeler le notaire', $brief);
        $this->assertStringNotContainsString('6. Trésorerie', $brief);
        $this->assertStringContainsString('⚠️ Lucan Finance (pro) injoignable : sections 2, 3, 4, 5 et 6 incomplètes', $brief);
        $this->assertStringContainsString('⚠️ Lucan Finance (Foyer) injoignable : sections 2, 3, 4 et 6 incomplètes', $brief);
        // Une seule nouvelle tentative par organisation.
        Http::assertSentCount(4);
    }

    public function test_mac_stale_or_absent_gives_a_warning(): void
    {
        $this->fakeFinance();
        $this->assertStringContainsString('⚠️ Mac : aucune nouvelle (sections 2, 3, 4 et 5 incomplètes)', app(Reports::class)->dailyBrief());

        $this->snapshot(now()->setTime(3, 30));
        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringContainsString('⚠️ Mac : dernières nouvelles à 03:30 (sections 2, 3, 4 et 5 peut-être incomplètes)', $brief);
        $this->assertStringContainsString('• EDF : 84,20 € le 03/12 (prélèvement)', $brief);
    }

    public function test_night_covers_bugs_and_errors_since_the_previous_brief(): void
    {
        $this->fakeFinance();
        Setting::put('brief.last_sent_at', now()->subDay()->toIso8601String());
        $this->snapshot(now()->subDay()->subHour(), ['bugs' => [['app' => 'Lucan Booth', 'nombre' => 5, 'critiques' => 5]]]);
        $this->snapshot(now()->subHours(5), ['bugs' => [['app' => 'Lucan Finance', 'nombre' => 1, 'critiques' => 0]]]);
        $this->snapshot(now()->subMinutes(10), ['bugs' => [['app' => 'Lucan Finance', 'nombre' => 2, 'critiques' => 1], ['app' => 'Sourcing Immo', 'nombre' => 1, 'critiques' => 0]]]);
        $this->agentError('chef', now()->subHours(2));
        $this->agentError('chef', now()->subHours(3));
        $this->agentError('mail', now()->subDays(2));
        DB::table('failed_jobs')->insert(['uuid' => 'a', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subHour()]);

        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringContainsString('• Bugs : Lucan Finance 3, dont 1 critique, Sourcing Immo 1', $brief);
        $this->assertStringNotContainsString('Lucan Booth', $brief);
        $this->assertStringContainsString('• Erreurs des agents : chef 2', $brief);
        $this->assertStringContainsString('• Tâches de fond en échec : 1', $brief);
    }

    public function test_backup_failure_or_stale_is_flagged(): void
    {
        $this->fakeFinance(['sauvegarde' => ['statut' => 'echec', 'le' => '2026-11-30T03:00:02+01:00', 'fichier' => null, 'perimee' => false]]);
        $this->snapshot(now()->subMinutes(10));
        $this->assertStringContainsString('⚠️ Sauvegarde Lucan Finance : ÉCHEC à 03:00', app(Reports::class)->dailyBrief());

        $this->pro = ['sauvegarde' => ['statut' => 'ok', 'le' => '2026-11-29T03:00:12+01:00', 'fichier' => 'x', 'perimee' => true]];
        $this->assertStringContainsString('⚠️ Sauvegarde Lucan Finance : dernière réussie le 29/11 à 03:00 (cron manqué ?)', app(Reports::class)->dailyBrief());

        $this->pro = ['sauvegarde' => ['statut' => 'inconnu', 'le' => null, 'fichier' => null, 'perimee' => null]];
        $this->assertStringContainsString('⚠️ Sauvegarde Lucan Finance : journal illisible', app(Reports::class)->dailyBrief());
    }

    public function test_text_from_sources_is_html_escaped(): void
    {
        $this->fakeFinance(['tresorerie' => [$this->company(['societe' => 'A&B <i>SCI</i>'])]]);
        $this->snapshot(now()->subMinutes(10), ['a_payer' => [['organisation' => 'perso', 'emetteur' => '<b>EDF</b> & Co', 'montant' => 10, 'echeance' => '2026-12-01', 'echeance_estimee' => false, 'statut' => 'a_payer']]]);
        Task::create(['title' => '<a href="x">piège</a>', 'due_at' => now()->setTime(10, 0)]);

        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringContainsString('A&amp;B &lt;i&gt;SCI&lt;/i&gt;', $brief);
        $this->assertStringContainsString('&lt;b&gt;EDF&lt;/b&gt; &amp; Co', $brief);
        $this->assertStringContainsString('&lt;a href=&quot;x&quot;&gt;piège&lt;/a&gt;', $brief);
        $this->assertStringNotContainsString('<i>', $brief);
        $this->assertStringNotContainsString('<a ', $brief);
    }

    public function test_the_scheduled_command_records_the_send_but_jour_does_not(): void
    {
        $this->fakeFinance();
        $this->snapshot(now()->subMinutes(10));
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

        $this->postJson('/telegram/webhook', ['update_id' => 1, 'message' => ['message_id' => 1, 'text' => '/jour', 'from' => ['id' => 42], 'chat' => ['id' => 42], 'date' => time()]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'secret-test'])->assertOk();
        $this->assertNull(Setting::get('brief.last_sent_at'));

        $this->artisan('assistant:point-du-jour')->assertSuccessful();

        $this->assertSame(now()->toIso8601String(), Setting::get('brief.last_sent_at'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && str_starts_with($r['text'], '<b>Brief du lundi 30 novembre</b>'));
    }

    public function test_a_failed_telegram_send_keeps_the_previous_night_start(): void
    {
        $this->fakeFinance();
        $this->snapshot(now()->subMinutes(10));
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 502)]);

        $this->artisan('assistant:point-du-jour')->assertSuccessful();

        $this->assertNull(Setting::get('brief.last_sent_at'));
    }

    public function test_hidden_companies_are_left_out_of_treasury_and_total(): void
    {
        $this->fakeFinance(['tresorerie' => [
            $this->company(),
            $this->company(['societe' => 'GJ du Château', 'disponible' => 1000]),
            $this->company(['societe' => 'SAS FONTBLANQUE', 'disponible' => 2000]),
        ]]);
        $this->snapshot(now()->subMinutes(10));

        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringNotContainsString('Château', $brief);
        $this->assertStringNotContainsString('FONTBLANQUE', $brief);
        $this->assertStringContainsString('Total pro : 18 420 € · Foyer : 7 900 €', $brief);

        config(['assistant.brief.hidden_companies' => []]);
        $this->assertStringContainsString('• GJ du Château : 1 000 €', app(Reports::class)->dailyBrief());
    }

    public function test_a_statement_older_than_thirty_days_is_flagged(): void
    {
        $this->fakeFinance(['tresorerie' => [
            $this->company(['societe' => 'Ancienne', 'place' => 0, 'sous_seuil' => false, 'dernier_releve' => '2026-10-29']),
            $this->company(['societe' => 'Limite', 'place' => 0, 'sous_seuil' => false, 'dernier_releve' => '2026-10-31']),
            $this->company(['societe' => 'Jamais', 'place' => 0, 'sous_seuil' => false, 'dernier_releve' => null]),
        ]]);
        $this->snapshot(now()->subMinutes(10));

        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringContainsString('• Ancienne : 18 420 € (⚠️ relevé du 29/10)', $brief);
        $this->assertStringContainsString('• Limite : 18 420 € (relevé du 31/10)', $brief);
        $this->assertStringContainsString('• Jamais : 18 420 € (⚠️ aucun relevé)', $brief);
        $this->assertStringContainsString('• Foyer — Compte joint : 5 200 € (relevé du 25/11)', $brief);
    }

    public function test_only_the_three_oldest_blocked_tasks_are_listed(): void
    {
        $this->fakeFinance();
        $this->snapshot(now()->subMinutes(10));
        foreach (range(1, 9) as $i) {
            Task::create(['title' => "Bloquée {$i}", 'status' => 'bloquee'])->forceFill(['created_at' => now()->subDays(20 - $i)])->save();
        }
        Task::whereKey(9)->first()->forceFill(['created_at' => now()->subDays(30)])->save();

        $brief = app(Reports::class)->dailyBrief();

        $this->assertStringContainsString("Bloquées\n• #9 Bloquée 9\n• #1 Bloquée 1\n• #2 Bloquée 2\n… et 6 autres, /taches", $brief);
        $this->assertStringNotContainsString('Bloquée 3', $brief);

        Task::whereKey([4, 5, 6, 7, 8])->delete();
        $this->assertStringContainsString("• #2 Bloquée 2\n… et 1 autre, /taches", app(Reports::class)->dailyBrief());

        Task::whereKey(3)->delete();
        $this->assertStringNotContainsString('autre', app(Reports::class)->dailyBrief());
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    private function fakeFinance(array $pro = []): void
    {
        $this->pro = $pro;
        Http::fake(['finance.test/*' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer jeton-foyer')
            ? Http::response($this->financePayload('foyer'))
            : Http::response($this->financePayload('pro', $this->pro))]);
    }

    private function financePayload(string $org, array $override = []): array
    {
        if ($org === 'foyer') {
            return [
                'organisation' => ['type' => 'foyer'],
                'echeances' => [], 'obligations' => [],
                'tresorerie' => [$this->company(['societe' => 'Foyer Bretillard', 'disponible' => 7900, 'place' => 0, 'seuil' => null, 'sous_seuil' => false, 'dernier_releve' => '2026-11-27', 'comptes' => [
                    ['libelle' => 'Compte joint', 'titulaire' => 'Joint', 'type' => 'courant', 'disponible' => true, 'solde' => 5200, 'dernier_releve' => '2026-11-25'],
                    ['libelle' => 'Compte Guillaume', 'titulaire' => 'Guillaume', 'type' => 'courant', 'disponible' => true, 'solde' => 2700, 'dernier_releve' => '2026-11-27'],
                ]])],
                'a_traiter' => ['factures_a_verifier' => 0, 'a_categoriser' => 12, 'apports_a_attribuer' => 0, 'avances_a_revoir' => 0],
                'sauvegarde' => null,
            ];
        }

        return $override + [
            'organisation' => ['type' => 'pro'],
            'echeances' => [
                ['pret' => 'CIC n° 99', 'societe' => 'Lucan Horizon', 'numero' => 4, 'date' => '2026-10-05', 'total' => 400, 'statut' => 'manquante'],
                ['pret' => 'CIC n° 1234', 'societe' => 'Lucan Horizon', 'numero' => 3, 'date' => '2026-12-05', 'total' => 1245.3, 'statut' => 'a_venir'],
            ],
            'obligations' => [
                ['libelle' => 'Comptes annuels', 'pret' => 'CIC n° 1234', 'societe' => 'Lucan Horizon', 'echeance' => '2026-12-31', 'en_retard' => false],
                ['libelle' => 'Attestation d\'assurance', 'pret' => 'CIC n° 99', 'societe' => 'Lucan Horizon', 'echeance' => '2026-11-01', 'en_retard' => true],
            ],
            'tresorerie' => [$this->company()],
            'a_traiter' => ['factures_a_verifier' => 3, 'a_categoriser' => 0, 'apports_a_attribuer' => 0, 'avances_a_revoir' => 0],
            'sauvegarde' => ['statut' => 'ok', 'le' => '2026-11-30T03:00:12+01:00', 'fichier' => 'lucan-finance-20261130-030001.sql.gz.age', 'perimee' => false],
        ];
    }

    private function company(array $override = []): array
    {
        return $override + [
            'societe' => 'Lucan Horizon', 'disponible' => 18420, 'place' => 30000, 'seuil' => 20000, 'sous_seuil' => true, 'dernier_releve' => '2026-11-26',
            'comptes' => [['libelle' => 'Compte courant', 'titulaire' => null, 'type' => 'courant', 'disponible' => true, 'solde' => 18420, 'dernier_releve' => '2026-11-26']],
        ];
    }

    private function snapshot($receivedAt, array $override = []): MacSnapshot
    {
        return MacSnapshot::create([
            'version' => 1, 'generated_at' => $receivedAt, 'received_at' => $receivedAt,
            'payload' => $override + [
                'version' => 1,
                'genere_le' => $receivedAt->toIso8601String(),
                'a_payer' => [
                    ['organisation' => 'perso', 'emetteur' => 'EDF', 'montant' => 84.2, 'echeance' => '2026-12-03', 'echeance_estimee' => false, 'statut' => 'prelevement'],
                    ['organisation' => 'perso', 'emetteur' => 'Orange', 'montant' => 39.99, 'echeance' => '2026-12-15', 'echeance_estimee' => false, 'statut' => 'a_payer'],
                ],
                'garanties' => [
                    ['produit' => 'Lave-linge', 'emetteur' => 'Darty', 'fin' => '2026-12-20'],
                    ['produit' => 'Téléviseur', 'emetteur' => 'Fnac', 'fin' => '2027-03-01'],
                ],
                'a_valider' => ['factures_pro' => ['a_valider' => 2, 'a_choisir' => 0, 'vers_perso' => 0, 'envoi_en_cours' => 0]],
                'bugs' => [['app' => 'Lucan Finance', 'nombre' => 2, 'critiques' => 1]],
                'sante' => ['dernier_tri_reussi' => $receivedAt->toIso8601String(), 'echecs' => [], 'finance_echecs_consecutifs' => ['lucan' => 0, 'foyer' => 0]],
                'sauvegardes' => ['index_papiers' => ['statut' => 'ok', 'le' => '2026-11-30T03:30:40+01:00']],
            ],
        ]);
    }

    private function mail(string $status): array
    {
        return ['box' => 'lucan_horizon', 'uid' => '1', 'message_id' => '<m1@test>', 'from_email' => 'eva@example.com', 'subject' => 'Devis', 'status' => $status];
    }

    private function agentError(string $agent, $at): void
    {
        AgentRun::create(['agent' => $agent, 'model' => 'm', 'error' => 'boom'])->forceFill(['created_at' => $at])->save();
    }
}
