<?php

namespace App\Services\Rachats;

use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Google Sheet « Veille entreprises » du compte guillaume.lucan.immo@gmail.com (API Sheets, OAuth).
 * Droit drive.file seulement : l'assistant ne voit que les fichiers qu'il a créés. Le jeton de
 * rafraîchissement est chiffré en base (Setting), jamais journalisé ni affiché.
 */
class GoogleSheet
{
    public const SCOPES = 'openid email https://www.googleapis.com/auth/drive.file';

    private const TOKEN_KEY = 'rachats.google.refresh_token';

    private const SHEET_KEY = 'rachats.google.sheet_id';

    private const API = 'https://sheets.googleapis.com/v4/spreadsheets';

    public function configured(): bool
    {
        return filled(config('services.google_sheets.client_id')) && filled(config('services.google_sheets.client_secret'));
    }

    public function connected(): bool
    {
        return $this->configured() && filled(Setting::get(self::TOKEN_KEY));
    }

    /** Lien d'autorisation à ouvrir une fois, valable 30 minutes. */
    public function authorizationUrl(): string
    {
        $state = Str::random(40);
        Cache::put("rachats:google:state:{$state}", true, now()->addMinutes(30));

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google_sheets.client_id'),
            'redirect_uri' => route('google.sheets.callback'),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'login_hint' => config('services.google_sheets.account'),
            'state' => $state,
        ]);
    }

    /**
     * Retour de Google : vérifie le lien et le compte, puis enregistre le jeton chiffré.
     *
     * @return string adresse du compte autorisé
     */
    public function authorize(string $code, string $state): string
    {
        if ($state === '' || ! Cache::pull("rachats:google:state:{$state}")) {
            throw new RuntimeException('Lien d\'autorisation inconnu ou expiré : relancez php artisan rachats:google-autoriser.');
        }

        $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('services.google_sheets.client_id'),
            'client_secret' => config('services.google_sheets.client_secret'),
            'code' => $code,
            'redirect_uri' => route('google.sheets.callback'),
            'grant_type' => 'authorization_code',
        ])->throw();

        // Le jeton d'identité vient directement de Google (HTTPS) : sa charge utile suffit à lire le compte.
        $payload = json_decode(base64_decode(strtr(explode('.', (string) $response->json('id_token'))[1] ?? '', '-_', '+/')), true);
        $email = strtolower((string) ($payload['email'] ?? ''));
        $expected = strtolower((string) config('services.google_sheets.account'));
        if ($email !== $expected) {
            throw new RuntimeException("Compte {$email} refusé : connectez-vous avec {$expected}.");
        }
        // Google laisse décocher chaque droit : sans drive.file, le jeton ne sert à rien.
        if (! in_array('https://www.googleapis.com/auth/drive.file', explode(' ', (string) $response->json('scope')), true)) {
            throw new RuntimeException('Accès aux fichiers non accordé : relancez l\'autorisation et cochez la case « fichiers Google Drive ».');
        }
        if (blank($response->json('refresh_token'))) {
            throw new RuntimeException('Google n\'a pas donné de jeton de rafraîchissement : relancez l\'autorisation.');
        }

        Setting::put(self::TOKEN_KEY, Crypt::encryptString((string) $response->json('refresh_token')));
        Cache::forget('rachats:google:access_token');

        return $email;
    }

    /** Identifiant du classeur, créé au premier appel avec ses onglets. */
    public function spreadsheetId(array $tabs): string
    {
        $id = Setting::get(self::SHEET_KEY);
        if ($id) {
            return $id;
        }

        $response = $this->request()->post(self::API, [
            'properties' => ['title' => config('services.google_sheets.title'), 'locale' => 'fr_FR', 'timeZone' => 'Europe/Paris'],
            'sheets' => array_map(fn (string $title) => ['properties' => ['title' => $title, 'gridProperties' => ['frozenRowCount' => 1]]], array_keys($tabs)),
        ])->throw();
        $id = (string) $response->json('spreadsheetId');
        Setting::put(self::SHEET_KEY, $id);

        foreach ($response->json('sheets') as $sheet) {
            $title = $sheet['properties']['title'];
            $this->values($id, "'{$title}'!A1", [$tabs[$title]]);
        }

        return $id;
    }

    public function url(string $id): string
    {
        return "https://docs.google.com/spreadsheets/d/{$id}/edit";
    }

    /** @return list<list<mixed>> */
    public function read(string $id, string $range): array
    {
        return (array) $this->request()->get(self::API."/{$id}/values/".rawurlencode($range))->throw()->json('values', []);
    }

    /** Écrit des valeurs telles quelles (RAW : un texte commençant par « = » n'est jamais une formule). */
    public function values(string $id, string $range, array $rows): void
    {
        $this->request()->put(self::API."/{$id}/values/".rawurlencode($range).'?valueInputOption=RAW', ['values' => $rows])->throw();
    }

    /**
     * Plusieurs plages en un seul appel, valeurs écrites telles quelles (RAW).
     *
     * @param  array<string, list<list<mixed>>>  $ranges  plage → lignes
     */
    public function batchValues(string $id, array $ranges): void
    {
        if ($ranges === []) {
            return;
        }
        $data = [];
        foreach ($ranges as $range => $rows) {
            $data[] = ['range' => $range, 'values' => $rows];
        }
        $this->request()->post(self::API."/{$id}/values:batchUpdate", ['valueInputOption' => 'RAW', 'data' => $data])->throw();
    }

    /** @param  list<array<string, mixed>>  $requests */
    public function batchUpdate(string $id, array $requests): array
    {
        return (array) $this->request()->post(self::API."/{$id}:batchUpdate", ['requests' => $requests])->throw()->json();
    }

    /** @return array<string, int> identifiant numérique de chaque onglet */
    public function tabIds(string $id): array
    {
        return collect($this->request()->get(self::API."/{$id}", ['fields' => 'sheets.properties'])->throw()->json('sheets'))
            ->mapWithKeys(fn ($s) => [$s['properties']['title'] => (int) $s['properties']['sheetId']])->all();
    }

    private function request(): PendingRequest
    {
        if (! $this->connected()) {
            throw new RuntimeException('Google Sheet non autorisée : php artisan rachats:google-autoriser.');
        }

        return Http::withToken($this->accessToken())->timeout(30)->retry(2, 2000, throw: false);
    }

    private function accessToken(): string
    {
        return Cache::remember('rachats:google:access_token', now()->addMinutes(50), function () {
            return (string) Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('services.google_sheets.client_id'),
                'client_secret' => config('services.google_sheets.client_secret'),
                'refresh_token' => Crypt::decryptString((string) Setting::get(self::TOKEN_KEY)),
                'grant_type' => 'refresh_token',
            ])->throw()->json('access_token');
        });
    }
}
