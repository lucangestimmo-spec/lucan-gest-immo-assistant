<?php

namespace Tests\Feature;

use App\Models\AcquisitionSignal;
use App\Models\AcquisitionTarget;
use App\Models\Setting;
use App\Services\Rachats\Collector;
use App\Services\Rachats\Sources\AlertMails;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Veille Rachat, étape 2 : critères sans IA (secteur, zone, taille), anti-doublon par SIREN et par
 * annonce, liste de surveillance, offres ASPAJ, annonces extraites des alertes mail, simulation.
 */
class RachatsCollectorTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** Fiches de l'API Recherche d'entreprises, par SIREN. */
    private array $companies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(6, 30));
        config([
            'veille_entreprises.surveillance' => ['842463663' => 'Apéro Team', '448199877' => 'Ateliers Bio de Provence'],
            'mailboxes.boxes' => [],
        ]);
        $this->companies = [
            '111111111' => $this->company('111111111', 'CONSERVERIE DU VENTOUX', '10.39B', '84', '12', null),
            '222222222' => $this->company('222222222', 'LE BISTROT', '56.10A', '84', '12', 900000),
            '333333333' => $this->company('333333333', 'AGENCE CONSEIL PARIS', '70.22Z', '75', '21', 5000000),
            '444444444' => $this->company('444444444', 'BISCUITERIE DU NORD', '10.72Z', '59', 'NN', 3000000),
            '555555555' => $this->company('555555555', 'PETITE TAPENADE', '10.84Z', '13', '01', null),
            '842463663' => $this->company('842463663', 'APERO TEAM', '10.89Z', '84', '03', null),
            '448199877' => $this->company('448199877', 'ATELIERS BIO DE PROVENCE', '10.73Z', '84', '12', 7087821),
        ];
    }

    public function test_bodacc_keeps_targets_matching_sector_zone_and_size_and_skips_them_on_the_next_run(): void
    {
        Sleep::fake();
        $this->fakeSources(collective: [
            $this->notice('A1', '111111111', "Jugement d'ouverture d'une procédure de redressement judiciaire"),
            $this->notice('A2', '222222222', "Jugement d'ouverture de liquidation judiciaire"),
            $this->notice('A3', '333333333', "Jugement d'ouverture d'une procédure de sauvegarde"),
            $this->notice('A4', '444444444', 'Jugement arrêtant un plan de cession'),
            $this->notice('A5', '555555555', 'Jugement de conversion en liquidation judiciaire'),
            $this->notice('A6', '111111111', "Jugement de clôture pour insuffisance d'actif"),
            $this->notice('A7', '666666666', "Jugement d'ouverture de liquidation judiciaire", 'pp'),
            // Avis qui cite seulement un jugement passé (02/12 : quatre cibles retenues à tort sur le VPS).
            $this->notice('A8', '448199877', "Liste des créances nées après le jugement d'ouverture d'une procédure de redressement judiciaire"),
        ]);

        $report = app(Collector::class)->run(['bodacc']);

        $this->assertSame('2026-12-01', Setting::get('rachats.bodacc.depuis'));
        $this->assertSame(5, $report['bodacc']['vues']);
        $this->assertSame(['secteur exclu' => 1, 'hors zone' => 1, 'trop petite' => 1], $report['bodacc']['ecartees']);
        $this->assertEqualsCanonicalizing(['111111111', '444444444'], AcquisitionTarget::pluck('siren')->all());

        $ventoux = AcquisitionTarget::where('siren', '111111111')->first();
        $this->assertSame(['difficulte', 'bodacc', 'agroalimentaire', '84', 'prioritaire'], [$ventoux->type, $ventoux->source, $ventoux->sector, $ventoux->department, $ventoux->zone]);
        $this->assertSame('hors_zone', AcquisitionTarget::where('siren', '444444444')->value('zone'), 'Agroalimentaire hors zone : gardé');

        $again = app(Collector::class)->run(['bodacc']);

        $this->assertSame(2, $again['bodacc']['deja_vues']);
        $this->assertSame([], $again['bodacc']['retenues']);
        $this->assertSame(2, AcquisitionTarget::count());
        $this->assertSame(2, AcquisitionSignal::count());
    }

    public function test_conciliation_homologation_is_collected_with_the_same_filters(): void
    {
        Sleep::fake();
        $this->fakeSources(collective: [
            $this->notice('C1', '111111111', "Jugement d'homologation de l'accord", 'pm', 'conciliation', 'Procédures de conciliation'),
            $this->notice('C2', '222222222', "Jugement d'homologation de l'accord", 'pm', 'conciliation', 'Procédures de conciliation'),
            $this->notice('C3', '444444444', 'Jugement constatant la caducité de l\'accord', 'pm', 'conciliation', 'Procédures de conciliation'),
        ]);

        $report = app(Collector::class)->run(['bodacc']);

        $this->assertSame(['111111111'], AcquisitionTarget::pluck('siren')->all());
        $this->assertSame(['secteur exclu' => 1], $report['bodacc']['ecartees'], 'Restauration écartée ; autre jugement de conciliation ignoré');
        $this->assertSame(['difficulte', 'conciliation'], [AcquisitionTarget::value('type'), AcquisitionSignal::value('kind')]);
    }

    public function test_conciliation_homologation_on_a_watched_company_raises_an_immediate_alert(): void
    {
        Sleep::fake();
        Log::spy();
        $this->fakeSources(watched: [
            $this->notice('W3', '842463663', "Jugement d'homologation de l'accord", 'pm', 'conciliation', 'Procédures de conciliation'),
            $this->notice('W4', '842463663', null, 'pm', 'modification', 'Modifications diverses'),
        ]);

        app(Collector::class)->run(['surveillance']);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => $message === 'Veille Rachat : homologation de conciliation sur Apéro Team (842463663), société surveillée');
        $this->assertSame(['conciliation', 'modification'], AcquisitionSignal::where('watched', true)->orderBy('id')->pluck('kind')->all());
    }

    public function test_unknown_size_is_kept_in_agrifood_and_leisure_only(): void
    {
        Sleep::fake();
        $this->companies += [
            '771111111' => $this->company('771111111', 'HUILERIE INCONNUE', '10.41A', '84', 'NN', null),
            '772222222' => $this->company('772222222', 'JOUETS DU SUD', '32.40Z', '30', null, null),
            '773333333' => $this->company('773333333', 'CONSEIL INCONNU', '70.22Z', '84', 'NN', null),
            '774444444' => $this->company('774444444', 'MINI CONSERVERIE', '10.39B', '84', '00', null),
        ];
        $this->fakeSources(collective: [
            $this->notice('U1', '771111111', "Jugement d'ouverture de liquidation judiciaire"),
            $this->notice('U2', '772222222', "Jugement d'ouverture de liquidation judiciaire"),
            $this->notice('U3', '773333333', "Jugement d'ouverture de liquidation judiciaire"),
            $this->notice('U4', '774444444', "Jugement d'ouverture de liquidation judiciaire"),
        ]);

        $report = app(Collector::class)->run(['bodacc']);

        $this->assertEqualsCanonicalizing(['771111111', '772222222'], AcquisitionTarget::pluck('siren')->all());
        $this->assertSame(['trop petite' => 2], $report['bodacc']['ecartees'], 'Autre secteur inconnu, ou agroalimentaire connu sans salarié : écartés');
    }

    public function test_unreachable_company_record_is_counted_and_retried_on_the_next_run(): void
    {
        Sleep::fake();
        $this->companies['111111111'] = null; // l'API renvoie une erreur pour cette fiche
        $this->fakeSources(collective: [
            $this->notice('A1', '111111111', "Jugement d'ouverture d'une procédure de redressement judiciaire"),
            $this->notice('A4', '444444444', 'Jugement arrêtant un plan de cession'),
        ]);

        $report = app(Collector::class)->run(['bodacc']);

        $this->assertSame(['fiche injoignable' => 1], $report['bodacc']['ecartees']);
        $this->assertSame(['444444444'], AcquisitionTarget::pluck('siren')->all());
        $this->assertNull(Setting::get('rachats.bodacc.depuis'), 'Le prochain passage repart de la même date');
    }

    public function test_watchlist_only_records_and_alerts_and_a_procedure_alone_turns_a_watched_company_into_a_target(): void
    {
        Sleep::fake();
        Log::spy();
        $managementChange = $this->notice('W3', '448199877', null, 'pm', 'modification', 'Modifications diverses') + [
            'modificationsgenerales' => json_encode(['descriptif' => 'Modification survenue sur l\'administration.']),
        ];
        $managementChange['listepersonnes'] = json_encode(['personne' => ['typePersonne' => 'pm', 'denomination' => 'ATELIERS BIO DE PROVENCE', 'administration' => 'Président : JEAN DURAND']]);
        $this->fakeSources(watched: [
            $this->notice('W1', '842463663', null, 'pm', 'vente', 'Ventes et cessions'),
            $this->notice('W2', '842463663', "Jugement d'ouverture d'une procédure de redressement judiciaire"),
            $managementChange,
        ]);
        // Étape 6 : chaque publication part aussi sur le bot Lucan Rachats.
        config(['veille_entreprises.telegram.token' => 'rachats-token', 'veille_entreprises.telegram.allowed_user_ids' => [42]]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $report = app(Collector::class)->run(['surveillance']);

        $this->assertSame([
            'Apéro Team (842463663) : Ventes et cessions',
            "Apéro Team (842463663) : Procédures collectives, Jugement d'ouverture d'une procédure de redressement judiciaire",
            'Ateliers Bio de Provence (448199877) : Modifications diverses',
        ], $report['surveillance']['publications']);
        $this->assertSame(3, AcquisitionSignal::where('watched', true)->count());
        $this->assertSame(['842463663' => 'difficulte'], AcquisitionTarget::pluck('type', 'siren')->all(), 'Seule la procédure fait une cible');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => $message === 'Veille Rachat : changement de direction chez Ateliers Bio de Provence (448199877), société surveillée'
            && $context['direction'] === 'Président : JEAN DURAND');

        $alerts = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/botrachats-token/sendMessage'))->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertSame([
            '<b>📌 Publication BODACC</b> · Apéro Team (842463663), société surveillée',
            '<b>🚨 Procédure collective</b> · Apéro Team (842463663), société surveillée',
            '<b>👤 Changement de direction</b> · Ateliers Bio de Provence (448199877), société surveillée',
        ], $alerts->map(fn ($m) => strtok($m['text'], "\n"))->all());
        $this->assertStringContainsString('Cible #1 : analysée au prochain passage de la veille.', $alerts[1]['text']);
        $this->assertSame('r:1:etudier', $alerts[1]['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertArrayNotHasKey('reply_markup', $alerts[2], 'changement de direction : alerte sans analyse');
    }

    public function test_aspaj_offers_are_recorded_once_with_their_department(): void
    {
        $this->fakeSources();

        app(Collector::class)->run(['aspaj']);
        $again = app(Collector::class)->run(['aspaj']);

        $this->assertSame([], $again['aspaj']['nouvelles']);
        $offer = AcquisitionTarget::where('listing_key', 'aspaj|https://www.aspaj.fr/annonce/conserverie/')->firstOrFail();
        $this->assertSame(['difficulte', 'aj_mj', '84', 'prioritaire'], [$offer->type, $offer->source, $offer->department, $offer->zone]);
        $this->assertSame(2, AcquisitionTarget::count());
    }

    public function test_flippa_alert_mails_are_never_read(): void
    {
        $this->assertTrue(AlertMails::isExcludedSender('notifications@flippa.com'));
        $this->assertTrue(AlertMails::isExcludedSender('Deals@Mail.Flippa.com'));
        $this->assertFalse(AlertMails::isExcludedSender('news@emailing.fusacq.com'));
        $this->assertFalse(AlertMails::isExcludedSender('contact@notflippa.com'));
    }

    public function test_alert_mail_listings_are_extracted_once_and_deduplicated_by_reference(): void
    {
        $this->fakeSources(listings: [
            ['titre' => 'Fabricant de tapenades', 'type' => 'a_vendre', 'departement' => '84', 'ca' => 3200000, 'ebe' => 420000, 'reference' => 'V93529', 'url' => 'https://link.fusacq.com/1'],
            ['titre' => 'Biscuiterie en RJ', 'type' => 'difficulte', 'departement' => '30', 'reference' => 'V93945', 'date_limite' => '2026-12-07'],
        ]);
        $collector = app(Collector::class);
        $mail = ['box' => 'lucan_horizon', 'message_id' => '<1@fusacq>', 'from' => 'news@emailing.fusacq.com', 'subject' => 'La sélection hebdomadaire', 'received_at' => 'Tue, 01 Dec 2026 08:00:00 +0100', 'text' => '…'];

        $first = $collector->registerMail($mail);
        $sameMail = $collector->registerMail($mail);
        $otherMailSameListings = $collector->registerMail(['message_id' => '<2@fusacq>'] + $mail);

        $this->assertCount(2, $first);
        $this->assertSame([], $sameMail);
        $this->assertSame([], $otherMailSameListings, 'Mêmes références : aucune nouvelle annonce');
        Http::assertSentCount(2); // le même mail n'est pas renvoyé à l'IA

        $rj = AcquisitionTarget::where('listing_key', 'emailing.fusacq.com|v93945')->firstOrFail();
        $this->assertSame(['difficulte', 'annonce', '30', 'prioritaire'], [$rj->type, $rj->source, $rj->department, $rj->zone]);
        $this->assertSame('2026-12-07', $rj->details['annonce']['date_limite']);
        $this->assertSame(2, AcquisitionTarget::count());
    }

    public function test_a_failing_source_is_reported_without_stopping_the_others(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'bodacc-datadila.opendatasoft.com/*' => Http::response('panne', 503),
            'www.aspaj.fr/*' => Http::response($this->rss()),
        ]);

        $report = app(Collector::class)->run(['bodacc', 'aspaj']);

        $this->assertArrayHasKey('erreur', $report['bodacc']);
        $this->assertCount(2, $report['aspaj']['nouvelles']);
    }

    public function test_simulation_reports_without_saving_anything(): void
    {
        Sleep::fake();
        $this->fakeSources(
            collective: [$this->notice('A1', '111111111', "Jugement d'ouverture d'une procédure de redressement judiciaire")],
            watched: [$this->notice('W1', '842463663', null, 'pm', 'vente', 'Ventes et cessions')],
        );
        config(['veille_entreprises.telegram.token' => 'rachats-token', 'veille_entreprises.telegram.allowed_user_ids' => [42]]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $this->artisan('rachats:collecter', ['--source' => ['surveillance', 'bodacc'], '--simulation' => true])
            ->expectsOutputToContain('CONSERVERIE DU VENTOUX (84), agroalimentaire')
            ->assertSuccessful();

        $this->assertSame(0, AcquisitionTarget::count());
        $this->assertSame(0, AcquisitionSignal::count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.telegram.org'));

        // Le même passage, réel : l'alerte de surveillance part.
        $this->artisan('rachats:collecter', ['--source' => ['surveillance']])->assertSuccessful();
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/botrachats-token/sendMessage') && str_contains($request['text'], 'Apéro Team'));
    }

    private function fakeSources(array $collective = [], array $watched = [], array $listings = []): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'bodacc-datadila.opendatasoft.com/*' => function (Request $request) use ($collective, $watched) {
                return Http::response(str_contains($request['where'], 'registre=') ? $watched : $collective);
            },
            'recherche-entreprises.api.gouv.fr/*' => function (Request $request) {
                if (array_key_exists($request['q'], $this->companies) && $this->companies[$request['q']] === null) {
                    return Http::response('erreur', 500);
                }

                return Http::response(['results' => array_values(array_filter([$this->companies[$request['q']] ?? null]))]);
            },
            'www.aspaj.fr/*' => Http::response($this->rss()),
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => json_encode(['annonces' => $listings])]],
                'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
            ]),
        ]);
    }

    private function company(string $siren, string $name, string $naf, string $department, ?string $band, ?int $revenue): array
    {
        return [
            'siren' => $siren, 'nom_complet' => $name, 'activite_principale' => $naf, 'tranche_effectif_salarie' => $band,
            'etat_administratif' => 'A', 'date_creation' => '1990-01-01',
            'siege' => ['departement' => $department, 'code_postal' => $department.'000', 'libelle_commune' => 'Ville'],
            'finances' => $revenue !== null ? ['2025' => ['ca' => $revenue, 'resultat_net' => 10000]] : null,
            'dirigeants' => [['nom' => 'DUPONT', 'annee_de_naissance' => '1958']],
        ];
    }

    private function notice(string $id, string $siren, ?string $judgment, string $personType = 'pm', string $family = 'collective', string $familyLabel = 'Procédures collectives'): array
    {
        return [
            'id' => $id, 'dateparution' => '2026-11-30', 'familleavis' => $family, 'familleavis_lib' => $familyLabel,
            'numerodepartement' => '84', 'tribunal' => 'Greffe du Tribunal de Commerce d\'Avignon', 'commercant' => 'SOCIETE '.$siren,
            'registre' => [$siren, substr($siren, 0, 3).' '.substr($siren, 3, 3).' '.substr($siren, 6)],
            'listepersonnes' => json_encode(['personne' => ['typePersonne' => $personType, 'denomination' => 'SOCIETE '.$siren, 'activite' => 'fabrication']]),
            'jugement' => $judgment ? json_encode(['nature' => $judgment, 'date' => '2026-11-25']) : null,
            'url_complete' => "https://www.bodacc.fr/pages/annonces-commerciales-detail/?q.id=id:{$id}",
        ];
    }

    private function rss(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel><title>ASPAJ</title>
<item><title>RECHERCHE REPRENEURS EN PLAN DE CESSION &#8211; CONSERVERIE &#8211; AVIGNON (84)</title><link>https://www.aspaj.fr/annonce/conserverie/</link><pubDate>Mon, 30 Nov 2026 10:00:00 +0000</pubDate></item>
<item><title>RECHERCHE INVESTISSEURS &#8211; NETTOYAGE &#8211; LILLE (59)</title><link>https://www.aspaj.fr/annonce/nettoyage/</link><pubDate>Sun, 29 Nov 2026 10:00:00 +0000</pubDate></item>
</channel></rss>
XML;
    }
}
