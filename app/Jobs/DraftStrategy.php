<?php

namespace App\Jobs;

use App\Agents\StrategyAgent;
use App\Services\Telegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DraftStrategy implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public string $answers) {}

    public function handle(StrategyAgent $agent, Telegram $telegram): void
    {
        $result = $agent->draftInitial($this->answers);
        $telegram->send($result['text'], $result['buttons']);
    }
}
