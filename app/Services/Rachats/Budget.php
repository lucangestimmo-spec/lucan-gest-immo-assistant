<?php

namespace App\Services\Rachats;

use App\Models\AgentRun;
use App\Models\Setting;

/**
 * Dépense IA de la veille Rachat sur le mois en cours (appels dont l'agent commence par « rachats- »),
 * calculée depuis le journal agent_runs aux tarifs de config/veille_entreprises.php.
 */
class Budget
{
    public function __construct(private RachatsBot $bot) {}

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
        $spent = $this->spentThisMonth();
        $max = (float) config('veille_entreprises.max_usd_par_mois');
        if ($spent + $estimate <= $max) {
            $this->warnOnce($spent, $max);

            return true;
        }

        // Pause avant dépassement : un seul message par mois sur le bot Lucan Rachats.
        if (Setting::get('rachats.budget.pause') !== now()->format('Y-m')) {
            Setting::put('rachats.budget.pause', now()->format('Y-m'));
            $this->bot->send('⏸ <b>Veille Rachat en pause</b> : '.number_format($spent, 2, ',', ' ').' $ dépensés sur '.number_format($max, 2, ',', ' ')
                .' $ ce mois-ci. Les appels IA (tri, fouilles, fiches) reprendront le 1er du mois ; la collecte gratuite continue.');
        }

        return false;
    }

    /** Avertissement à 80 % du budget : un seul message par mois. */
    private function warnOnce(float $spent, float $max): void
    {
        $threshold = (float) config('veille_entreprises.budget_avertissement_pct');
        if ($max <= 0 || $spent < $max * $threshold / 100 || Setting::get('rachats.budget.avertissement') === now()->format('Y-m')) {
            return;
        }
        Setting::put('rachats.budget.avertissement', now()->format('Y-m'));
        $this->bot->send('⚠️ <b>Budget IA de la veille Rachat à '.round($spent / $max * 100).' %</b> : '.number_format($spent, 2, ',', ' ').' $ dépensés sur '
            .number_format($max, 2, ',', ' ').' $ ce mois-ci. Pause automatique à 100 %.');
    }
}
