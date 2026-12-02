<?php

namespace Tests\Feature;

use App\Models\AcquisitionTarget;
use App\Models\Setting;
use App\Services\Rachats\GoogleSheet;
use App\Services\Rachats\SheetExport;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Veille Rachat, étape 5 : autorisation Google limitée au compte guillaume.lucan.immo@gmail.com, puis
 * Google Sheet « Veille entreprises » (cibles notées, triées par score, statut et notes laissés à Guillaume)
 * et onglet « Surveillance ».
 */
class RachatsSheetTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** Numéros de cible déjà présents en colonne A, à partir de la ligne 2. */
    private array $existingRows = [];

    /** Compte renvoyé par Google dans le jeton d'identité. */
    private string $email = 'guillaume.lucan.immo@gmail.com';

    /** Droits accordés par Google (chaque case peut être décochée sur l'écran de consentement). */
    private string $grantedScopes = 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/drive.file';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(7, 0));
        config([
            'services.google_sheets.client_id' => 'client-id', 'services.google_sheets.client_secret' => 'client-secret',
            'veille_entreprises.surveillance' => ['321630782' => 'Biovence', '842463663' => 'Apéro Team'],
            'veille_entreprises.surveillance_notes' => [],
        ]);
    }

    public function test_authorization_is_kept_encrypted_and_only_for_the_expected_account(): void
    {
        $this->email = 'autre.compte@gmail.com';
        $this->fakeGoogle();
        $url = app(GoogleSheet::class)->authorizationUrl();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['openid email https://www.googleapis.com/auth/drive.file', 'guillaume.lucan.immo@gmail.com', 'offline'], [$query['scope'], $query['login_hint'], $query['access_type']]);

        $this->get('/google/sheets/callback?code=abc&state=inconnu')->assertForbidden();
        $this->get("/google/sheets/callback?code=abc&state={$query['state']}")->assertForbidden()->assertSee('autre.compte@gmail.com');
        $this->assertNull(Setting::get('rachats.google.refresh_token'));

        $this->email = 'guillaume.lucan.immo@gmail.com';
        $this->grantedScopes = 'openid https://www.googleapis.com/auth/userinfo.email';
        $url = app(GoogleSheet::class)->authorizationUrl();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->get("/google/sheets/callback?code=abc&state={$query['state']}")->assertForbidden()->assertSee('Accès aux fichiers non accordé');
        $this->assertNull(Setting::get('rachats.google.refresh_token'));

        $this->grantedScopes = 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/drive.file';
        $url = app(GoogleSheet::class)->authorizationUrl();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->get("/google/sheets/callback?code=abc&state={$query['state']}")->assertOk()
            ->assertSee('Autorisation enregistrée pour guillaume.lucan.immo@gmail.com')->assertDontSee('jeton-de-rafraichissement');

        $stored = Setting::get('rachats.google.refresh_token');
        $this->assertNotSame('jeton-de-rafraichissement', $stored);
        $this->assertSame('jeton-de-rafraichissement', Crypt::decryptString($stored));
        $this->get("/google/sheets/callback?code=abc&state={$query['state']}")->assertForbidden(); // lien à usage unique
    }

    public function test_first_run_creates_the_spreadsheet_with_both_tabs_and_their_headers(): void
    {
        $this->connect(sheetId: null);
        $this->fakeGoogle();

        $report = app(SheetExport::class)->run();

        $this->assertSame('https://docs.google.com/spreadsheets/d/feuille-1/edit', $report['url']);
        $this->assertSame('feuille-1', Setting::get('rachats.google.sheet_id'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === 'https://sheets.googleapis.com/v4/spreadsheets'
            && array_column(array_column($request['sheets'], 'properties'), 'title') === ['Veille entreprises', 'Surveillance']);
        Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), "'Veille entreprises'!A1")
            && $request['values'][0] === [...SheetExport::TARGET_COLUMNS, 'Statut', 'Mes notes']);
    }

    public function test_scored_targets_are_added_as_new_existing_rows_keep_status_and_notes_and_rows_are_sorted_by_score(): void
    {
        $this->connect();
        $known = $this->target(['name' => 'TERRE & MER PRODUCTION (MHPP)', 'score' => 76]);
        $new = $this->target(['name' => 'COMOLIVE', 'score' => 79, 'siren' => '612680272']);
        $this->target(['name' => 'PAS NOTÉE', 'score' => null, 'siren' => '333333333']);
        $this->target(['name' => 'FOUILLÉE À LA DEMANDE', 'type' => 'demande', 'siren' => '444444444']);
        $this->existingRows = [[(string) $known->id]];
        $this->fakeGoogle();

        $report = app(SheetExport::class)->run();

        $this->assertSame([1, 1], [$report['ajoutees'], $report['mises_a_jour']]);
        $writes = $this->valueWrites('Veille entreprises');
        $this->assertSame(["'Veille entreprises'!A2:AC2", "'Veille entreprises'!A3"], array_keys($writes));
        $this->assertCount(29, $writes["'Veille entreprises'!A2:AC2"], 'Statut et notes de Guillaume jamais réécrits');
        $row = $writes["'Veille entreprises'!A3"];
        $this->assertSame([$new->id, 79, 'COMOLIVE', 'Nouveau'], [$row[0], $row[2], $row[4], $row[29]]);
        $this->assertSame(['oui', 676_198, 'prix estimé ; surendettée : dont 2 k€ ; dette nette surestimée (sans trésorerie)'], [$row[17], $row[18], $row[20]]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'feuille-1:batchUpdate')
            && $request['requests'][0]['sortRange']['sortSpecs'] === [['dimensionIndex' => 2, 'sortOrder' => 'DESCENDING']]
            && $request['requests'][0]['sortRange']['range']['endRowIndex'] === 3);
    }

    public function test_watchlist_tab_shows_each_watched_company_with_its_last_publication(): void
    {
        $this->connect();
        $this->fakeGoogle();

        app(SheetExport::class)->run();

        $writes = $this->valueWrites('Surveillance');
        $this->assertSame([
            "'Surveillance'!A2:I2" => [['321630782', 'Biovence', '', '2026-11-24', 'Modifications diverses', "Modification survenue sur l'administration.", 'https://www.bodacc.fr/b2', 2, '2026-12-02']],
            "'Surveillance'!A3:I3" => [['842463663', 'Apéro Team', '', '', '', '', '', 0, '2026-12-02']],
        ], $writes);
    }

    private function connect(?string $sheetId = 'feuille-1'): void
    {
        Setting::put('rachats.google.refresh_token', Crypt::encryptString('jeton-de-rafraichissement'));
        if ($sheetId) {
            Setting::put('rachats.google.sheet_id', $sheetId);
        }
        Cache::forget('rachats:google:access_token');
    }

    /** @return array<string, list<list<mixed>>> plage → lignes écrites dans cet onglet */
    private function valueWrites(string $tab): array
    {
        $writes = [];
        foreach (Http::recorded(fn (Request $request) => str_ends_with($request->url(), 'values:batchUpdate')) as [$request]) {
            foreach ($request['data'] as $range) {
                if (str_starts_with($range['range'], "'{$tab}'")) {
                    $writes[$range['range']] = $tab === 'Surveillance' ? $range['values'] : $range['values'][0];
                }
            }
        }

        return $writes;
    }

    private function target(array $attributes): AcquisitionTarget
    {
        return AcquisitionTarget::create($attributes + [
            'siren' => '342790771', 'type' => 'difficulte', 'source' => 'bodacc', 'sector' => 'agroalimentaire', 'department' => '34', 'status' => 'nouveau',
            'revenue' => 12_107_535, 'ebe' => 287_954, 'ebe_source' => 'comptes_publies', 'accounts_year' => '2025',
            'details' => ['fiche' => [
                'sous_secteur' => 'olives', 'prix_estime' => 673_925, 'dette_nette' => ['montant' => 765_845], 'dette_nette_mention' => 'dette nette surestimée (sans trésorerie)',
                'financement' => ['prix_retenu' => 673_925, 'prix_max_estime' => 1_097_727, 'finançable' => 'oui', 'apport_necessaire' => 676_198, 'surendettement_mention' => 'surendettée : dont 2 k€'],
                'potentiel_ia' => 7, 'pistes_ia' => ['vente en ligne'], 'resume' => 'Olives de Provence.',
            ]],
        ]);
    }

    private function fakeGoogle(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => fn () => Http::response(['access_token' => 'acces', 'refresh_token' => 'jeton-de-rafraichissement', 'scope' => $this->grantedScopes,
                'id_token' => 'en-tete.'.rtrim(strtr(base64_encode(json_encode(['email' => $this->email])), '+/', '-_'), '=').'.signature']),
            'sheets.googleapis.com/v4/spreadsheets' => Http::response(['spreadsheetId' => 'feuille-1', 'sheets' => [
                ['properties' => ['sheetId' => 0, 'title' => 'Veille entreprises']], ['properties' => ['sheetId' => 7, 'title' => 'Surveillance']],
            ]]),
            'sheets.googleapis.com/v4/spreadsheets/feuille-1?*' => Http::response(['sheets' => [
                ['properties' => ['sheetId' => 0, 'title' => 'Veille entreprises']], ['properties' => ['sheetId' => 7, 'title' => 'Surveillance']],
            ]]),
            'sheets.googleapis.com/v4/spreadsheets/feuille-1/values/*' => fn (Request $request) => Http::response(
                $request->method() === 'GET' ? ['values' => str_contains(urldecode($request->url()), 'Veille entreprises') ? $this->existingRows : []] : []),
            'sheets.googleapis.com/*' => Http::response([]),
            'bodacc-datadila.opendatasoft.com/*' => Http::response([
                ['id' => 'B1', 'dateparution' => '2026-06-09', 'familleavis' => 'modification', 'familleavis_lib' => 'Modifications diverses', 'registre' => ['321630782'], 'url_complete' => 'https://www.bodacc.fr/b1'],
                ['id' => 'B2', 'dateparution' => '2026-11-24', 'familleavis' => 'modification', 'familleavis_lib' => 'Modifications diverses', 'registre' => ['321630782'],
                    'modificationsgenerales' => json_encode(['descriptif' => "Modification survenue sur l'administration."]), 'url_complete' => 'https://www.bodacc.fr/b2'],
            ]),
        ]);
    }
}
