<?php

namespace App\Services\Rachats;

use App\Models\AgentRun;

/**
 * Dépense IA de la veille Rachat sur le mois en cours (appels dont l'agent commence par « rachats- »),
 * calculée depuis le journal agent_runs aux tarifs de config/veille_entreprises.php.
 */
class Budget
{
    public function spentThisMonth(): float
    {
        $prices = (array) config('veille_entreprises.prix_modeles');
        $longPrompt = (array) config('veille_entreprises.prix_modeles_long_prompt');
        $searchPrice = (float) config('veille_entreprises.prix_recherche_web');
        $total = 0.0;

        AgentRun::where('agent', 'like', 'rachats-%')
            ->where('created_at', '>=', now()->startOfMonth())
            ->get(['model', 'output', 'input_tokens', 'output_tokens'])
            ->each(function (AgentRun $run) use ($prices, $longPrompt, $searchPrice, &$total) {
                [$in, $out] = $prices[$run->model] ?? [0, 0];
                if (isset($longPrompt[$run->model]) && ($run->input_tokens ?? 0) > $longPrompt[$run->model]['au_dela']) {
                    [$in, $out] = $longPrompt[$run->model]['prix'];
                }
                $total += ($run->input_tokens ?? 0) * $in / 1_000_000 + ($run->output_tokens ?? 0) * $out / 1_000_000;
                $searches = collect((array) $run->output)
                    ->filter(fn ($b) => ($b['type'] ?? null) === 'server_tool_use' && ($b['name'] ?? null) === 'web_search')
                    ->count();
                $total += $searches * $searchPrice;
            });

        return round($total, 4);
    }

    /** Assez de marge pour une dépense estimée à ce montant. */
    public function allows(float $estimate): bool
    {
        return $this->spentThisMonth() + $estimate <= (float) config('veille_entreprises.max_usd_par_mois');
    }
}
