<?php

namespace App\Jobs;

use App\Models\AcquisitionTarget;
use App\Services\Rachats\Alerts;
use App\Services\Rachats\Collector;
use App\Services\Rachats\Digger;
use App\Services\Rachats\Enricher;
use App\Services\Rachats\RachatsBot;
use App\Services\Telegram;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Fouille demandée (/fouiller, bouton [Fouiller], Chef) : une cible connue, ou une société par son SIREN,
 * même si elle n'est pas à vendre (enregistrée comme « demande », jamais triée ni notée d'office).
 * Une seule tentative : une fouille relancée par erreur coûterait deux fois.
 */
class DigCompany implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public ?int $targetId = null, public ?string $siren = null) {}

    public function handle(Digger $digger, Collector $collector, Enricher $enricher, Alerts $alerts, RachatsBot $bot): void
    {
        $target = $this->targetId !== null
            ? AcquisitionTarget::find($this->targetId)
            : AcquisitionTarget::where('siren', $this->siren)->first();
        if (! $target && $this->siren !== null && ($target = $collector->targetOnDemand($this->siren))) {
            $enricher->enrich($target);
        }
        if (! $target) {
            $bot->send('Fouille impossible : '.Telegram::e($this->siren ?? "#{$this->targetId}").' introuvable.');

            return;
        }

        $alerts->digResult($target->refresh(), $digger->dig($target));
    }

    public function failed(Throwable $e): void
    {
        app(RachatsBot::class)->send('La fouille de '.Telegram::e($this->siren ?? "#{$this->targetId}").' a échoué : '.Telegram::e(str($e->getMessage())->limit(200)));
    }
}
