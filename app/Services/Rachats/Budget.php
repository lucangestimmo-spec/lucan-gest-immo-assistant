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
        $total = AgentRun::where('agent', 'like', 'rachats-%')
            ->where('created_at', '>=', now()->startOfMonth())
            ->get(['model', 'output', 'input_tokens', 'output_tokens'])
            ->sum(fn (AgentRun $run) => $this->costOf($run));

        return round($total, 4);
    }

    /** Coût d'un appel : tokens au tarif du modèle (tarif long prompt au-delà du seuil), plus les recherches web. */
    public function costOf(AgentRun $run): float
    {
        [$in, $out] = config("veille_entreprises.prix_modeles.{$run->model}") ?? [0, 0];
        $longPrompt = config("veille_entreprises.prix_modeles_long_prompt.{$run->model}");
        if ($longPrompt && ($run->input_tokens ?? 0) > $longPrompt['au_dela']) {
            [$in, $out] = $longPrompt['prix'];
        }
        $searches = collect((array) $run->output)
            ->filter(fn ($b) => ($b['type'] ?? null) === 'server_tool_use' && ($b['name'] ?? null) === 'web_search')
            ->count();

        return ($run->input_tokens ?? 0) * $in / 1_000_000 + ($run->output_tokens ?? 0) * $out / 1_000_000
            + $searches * (float) config('veille_entreprises.prix_recherche_web');
    }

    /** Assez de marge pour une dépense estimée à ce montant. */
    public function allows(float $estimate): bool
    {
        return $this->spentThisMonth() + $estimate <= (float) config('veille_entreprises.max_usd_par_mois');
    }
}
