<?php

namespace App\Jobs;

use App\Agents\IdeaAgent;
use App\Models\Idea;
use App\Services\Telegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class EvaluateIdea implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public Idea $idea) {}

    public function handle(IdeaAgent $agent, Telegram $telegram): void
    {
        $result = $agent->evaluate($this->idea);
        $telegram->send($result['text'], $result['buttons']);
    }

    public function failed(Throwable $e): void
    {
        app(Telegram::class)->send("L'idée #{$this->idea->id} est bien enregistrée, mais son évaluation a échoué. Relance-la avec /evaluer {$this->idea->id}.");
    }
}
