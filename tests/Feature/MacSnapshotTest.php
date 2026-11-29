<?php

namespace Tests\Feature;

use App\Models\MacSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * POST /api/mac/instantane : jeton Bearer (empreinte seule dans .env, fermé par défaut),
 * liste blanche stricte des clés du contrat version 1, chaînes courtes.
 */
class MacSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'jeton-du-mac-de-test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['assistant.mac_snapshot.token_sha256' => hash('sha256', self::TOKEN)]);
    }

    public function test_the_entry_point_is_closed_without_a_configured_fingerprint(): void
    {
        config(['assistant.mac_snapshot.token_sha256' => null]);

        $this->push($this->payload())->assertForbidden();
        $this->assertSame(0, MacSnapshot::count());
    }

    public function test_a_missing_or_wrong_token_is_refused(): void
    {
        $this->push($this->payload(), token: null)->assertForbidden();
        $this->push($this->payload(), token: 'autre-jeton')->assertForbidden();
        $this->assertSame(0, MacSnapshot::count());
    }

    public function test_a_valid_snapshot_is_stored(): void
    {
        $this->freezeTime();

        $response = $this->push($this->payload())->assertCreated();

        $response->assertExactJson(['recu_le' => now()->toIso8601String()]);
        $snapshot = MacSnapshot::sole();
        $this->assertSame(1, $snapshot->version);
        $this->assertSame('EDF', $snapshot->payload['a_payer'][0]['emetteur']);
        $this->assertTrue($snapshot->generated_at->equalTo('2026-11-30T07:20:04+01:00'));
    }

    public function test_unknown_keys_are_refused(): void
    {
        $payload = $this->payload();
        $payload['objet_du_mail'] = 'Votre facture';
        $payload['a_payer'][0]['adresse'] = 'eva@example.com';

        $this->push($payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['objet_du_mail' => 'Clé inconnue.', 'a_payer.0.adresse' => 'Clé inconnue.']);
        $this->assertSame(0, MacSnapshot::count());
    }

    public function test_long_strings_are_refused(): void
    {
        $payload = $this->payload();
        $payload['garanties'][0]['produit'] = str_repeat('x', 121);

        $this->push($payload)->assertUnprocessable()->assertJsonValidationErrors(['garanties.0.produit' => 'Chaîne trop longue.']);
    }

    public function test_values_outside_the_contract_are_refused(): void
    {
        $payload = $this->payload();
        $payload['bugs'][0]['app'] = 'Application inconnue';
        $payload['sante']['echecs'][0]['commande'] = 'rm -rf';
        $payload['a_payer'][0]['statut'] = 'payee';

        $this->push($payload)->assertUnprocessable()->assertJsonValidationErrors(['bugs.0.app', 'sante.echecs.0.commande', 'a_payer.0.statut']);
    }

    public function test_the_version_header_is_required(): void
    {
        $this->push($this->payload(), version: null)->assertUnprocessable()->assertJsonValidationErrors(['version']);
    }

    public function test_an_oversized_body_is_refused(): void
    {
        $payload = $this->payload();
        $payload['garanties'] = array_fill(0, 2000, ['produit' => str_repeat('x', 100), 'emetteur' => 'Darty', 'fin' => '2026-12-20']);

        $this->push($payload)->assertStatus(413);
    }

    public function test_snapshots_older_than_fourteen_days_are_pruned(): void
    {
        MacSnapshot::create(['version' => 1, 'generated_at' => now()->subDays(15), 'received_at' => now()->subDays(15), 'payload' => []]);
        $recent = MacSnapshot::create(['version' => 1, 'generated_at' => now()->subDays(13), 'received_at' => now()->subDays(13), 'payload' => []]);

        $this->artisan('model:prune', ['--model' => [MacSnapshot::class]])->assertSuccessful();

        $this->assertSame([$recent->id], MacSnapshot::pluck('id')->all());
    }

    private function push(array $payload, ?string $token = self::TOKEN, ?string $version = '1'): TestResponse
    {
        $headers = array_filter(['Authorization' => $token ? "Bearer {$token}" : null, 'X-Snapshot-Version' => $version]);

        return $this->postJson('/api/mac/instantane', $payload, $headers);
    }

    private function payload(): array
    {
        return [
            'version' => 1,
            'genere_le' => '2026-11-30T07:20:04+01:00',
            'a_payer' => [['organisation' => 'perso', 'emetteur' => 'EDF', 'montant' => 84.20, 'echeance' => '2026-12-03', 'echeance_estimee' => false, 'statut' => 'prelevement']],
            'garanties' => [['produit' => 'Lave-linge', 'emetteur' => 'Darty', 'fin' => '2026-12-20']],
            'a_valider' => [
                'factures_pro' => ['a_valider' => 2, 'a_choisir' => 0, 'vers_perso' => 0, 'envoi_en_cours' => 0],
                'papiers' => ['a_confirmer' => 1, 'questions' => 1, 'erreur_lecture' => 0],
                'envois_finance' => ['lucan' => ['a_confirmer' => 0, 'erreur' => 0], 'foyer' => ['a_confirmer' => 0, 'erreur' => 0]],
                'a_payer_question' => 0,
                'sous_dossiers' => 0,
            ],
            'bugs' => [['app' => 'Lucan Finance', 'nombre' => 2, 'critiques' => 1, 'depuis' => '2026-11-29T19:00:00+01:00']],
            'sante' => [
                'dernier_tri_reussi' => '2026-11-30T07:10:02+01:00',
                'echecs' => [['commande' => 'papiers:mails', 'echecs' => 3, 'depuis' => '2026-11-30T02:10:00+01:00']],
                'finance_echecs_consecutifs' => ['lucan' => 0, 'foyer' => 0],
            ],
            'sauvegardes' => ['index_papiers' => ['statut' => 'ok', 'le' => '2026-11-30T03:30:40+01:00']],
        ];
    }
}
