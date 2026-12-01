<?php

namespace Tests\Feature;

use App\Agents\MailAgent;
use App\Models\AgentRun;
use App\Models\MailMessage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Tri des mails par le petit modèle : assez de place pour sa réflexion et sa réponse, et une réponse
 * coupée ou illisible reste visible dans le journal des appels IA.
 */
class MailAgentTriageTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_cut_off_triage_answer_is_recorded_as_an_error_in_the_ai_call_log(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => '{"categorie": "banque", "urgent": fal']],
            'stop_reason' => 'max_tokens',
            'usage' => ['input_tokens' => 2500, 'output_tokens' => 3000],
        ])]);
        $mail = MailMessage::create([
            'message_id' => Str::uuid().'@hb-immobilier.fr', 'direction' => 'entrant', 'box' => 'lucan_horizon',
            'from_email' => 'compta@hb-immobilier.fr', 'from_name' => 'H&B Immobilier', 'to' => [['name' => 'Guillaume', 'email' => 'lucan.horizon@gmail.com']],
            'cc' => [], 'subject' => 'RE: Dernier relevé de compte H&B Immobilier', 'received_at' => now()->subHour(), 'body_text' => 'Voici le relevé.',
        ]);

        try {
            app(MailAgent::class)->analyze($mail);
            $this->fail('Une réponse coupée doit échouer');
        } catch (RuntimeException $e) {
            $this->assertSame('Réponse JSON illisible de l\'agent mails-tri (arrêt : max_tokens).', $e->getMessage());
        }

        $this->assertSame('Réponse JSON illisible de l\'agent mails-tri (arrêt : max_tokens).', AgentRun::where('agent', 'mails-tri')->sole()->error);
        Http::assertSent(fn (Request $request) => $request['max_tokens'] === 3000);
    }
}
