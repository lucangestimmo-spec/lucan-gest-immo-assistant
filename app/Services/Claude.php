<?php

namespace App\Services;

use App\Agents\Tools\Tool;
use App\Models\AgentRun;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Appels à l'API Claude (Messages) avec journalisation de chaque appel dans agent_runs.
 */
class Claude
{
    /** Dernier appel journalisé, pour y noter une réponse illisible. */
    private ?AgentRun $lastRun = null;

    public function message(string $agent, string $model, string $system, array $messages, array $toolDefinitions = [], int $maxTokens = 2048): array
    {
        $body = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => $messages,
        ];
        if ($toolDefinitions) {
            $body['tools'] = $toolDefinitions;
        }

        $start = microtime(true);
        $run = $this->lastRun = AgentRun::create([
            'agent' => $agent,
            'model' => $model,
            'input' => ['messages' => $messages],
        ]);

        try {
            $response = Http::withHeaders([
                'x-api-key' => config('assistant.anthropic.key'),
                'anthropic-version' => '2023-06-01',
            ])
                ->timeout(120)
                ->retry(2, 3000, fn ($e) => $e instanceof ConnectionException
                    || in_array(optional($e->response ?? null)->status(), [429, 500, 529], true), throw: false)
                ->post('https://api.anthropic.com/v1/messages', $body);

            $response->throw();
            $json = $response->json();

            $run->update([
                'output' => $json['content'] ?? null,
                'input_tokens' => $json['usage']['input_tokens'] ?? null,
                'output_tokens' => $json['usage']['output_tokens'] ?? null,
                'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            ]);

            return $json;
        } catch (Throwable $e) {
            $run->update([
                'error' => $e->getMessage(),
                'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            ]);
            throw $e;
        }
    }

    /**
     * Boucle d'appels d'outils : le modèle appelle des outils jusqu'à donner une réponse texte.
     *
     * @param  array<string, Tool>  $tools  indexés par nom
     */
    public function runWithTools(string $agent, string $model, string $system, array $messages, array $tools, int $maxSteps = 6): string
    {
        $definitions = array_values(array_map(fn (Tool $t) => $t->definition(), $tools));

        for ($step = 0; $step < $maxSteps; $step++) {
            $response = $this->message($agent, $model, $system, $messages, $definitions);
            $content = $this->normalize($response['content'] ?? []);
            $messages[] = ['role' => 'assistant', 'content' => $content];

            if (($response['stop_reason'] ?? null) !== 'tool_use') {
                return $this->text($content);
            }

            $results = [];
            foreach ($content as $block) {
                if (($block['type'] ?? null) !== 'tool_use') {
                    continue;
                }
                $tool = $tools[$block['name']] ?? null;
                $isError = false;
                try {
                    $output = $tool ? $tool->handle((array) $block['input']) : "Outil inconnu : {$block['name']}";
                    $isError = $tool === null;
                } catch (Throwable $e) {
                    report($e);
                    $output = 'Erreur : '.$e->getMessage();
                    $isError = true;
                }
                $results[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $block['id'],
                    'content' => $output,
                    'is_error' => $isError,
                ];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        return "Je n'ai pas réussi à terminer cette demande, reformule-la ou découpe-la.";
    }

    /**
     * Demande une réponse JSON et la décode. Des outils serveur (recherche web…) peuvent être fournis :
     * le JSON est lu dans le texte final.
     */
    public function json(string $agent, string $model, string $system, string $prompt, int $maxTokens = 2048, array $toolDefinitions = []): array
    {
        $response = $this->message($agent, $model, $system."\n\nRéponds uniquement avec un objet JSON valide, sans texte autour ni bloc de code.", [
            ['role' => 'user', 'content' => $prompt],
        ], $toolDefinitions, $maxTokens);

        $text = $this->text($response['content'] ?? []);
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        // L'appel a réussi mais la réponse est inutilisable (souvent coupée par max_tokens) : visible dans le journal.
        $error = "Réponse JSON illisible de l'agent {$agent} (arrêt : ".($response['stop_reason'] ?? 'inconnu').').';
        $this->lastRun?->update(['error' => $error]);

        throw new RuntimeException($error);
    }

    public function text(array $content): string
    {
        return trim(implode("\n", array_map(
            fn ($b) => $b['text'] ?? '',
            array_filter($content, fn ($b) => ($b['type'] ?? null) === 'text')
        )));
    }

    /** Un input d'outil vide doit repartir comme objet JSON {} et non comme tableau []. */
    private function normalize(array $content): array
    {
        foreach ($content as $i => $block) {
            if (($block['type'] ?? null) === 'tool_use' && empty($block['input'])) {
                $content[$i]['input'] = (object) [];
            }
        }

        return $content;
    }
}
