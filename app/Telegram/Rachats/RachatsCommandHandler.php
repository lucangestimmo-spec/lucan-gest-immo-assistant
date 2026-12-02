<?php

namespace App\Telegram\Rachats;

use App\Models\AcquisitionTarget;
use App\Models\Setting;
use App\Services\Rachats\Alerts;
use App\Services\Rachats\Budget;
use App\Services\Rachats\Digger;
use App\Services\Rachats\GoogleSheet;
use App\Services\Rachats\OnDemand;
use App\Services\Rachats\RachatsBot;
use App\Services\Rachats\SheetExport;
use App\Services\Rachats\Watchlist;
use App\Services\Telegram;

/**
 * Commandes du bot Lucan Rachats, lues en base sans appel au modèle.
 */
class RachatsCommandHandler
{
    /** Menu affiché par Telegram (setMyCommands). */
    public const COMMANDS = [
        'rachats' => 'pipeline en cours',
        'fouiller' => 'fouiller une société (nom ou SIREN)',
        'surveiller' => 'ajouter une société à la surveillance',
        'criteres' => 'critères en vigueur',
        'budget' => 'dépense IA du mois',
        'aide' => 'aide',
    ];

    public function __construct(
        private RachatsBot $bot,
        private Alerts $alerts,
        private OnDemand $onDemand,
        private Budget $budget,
        private Digger $digger,
        private Watchlist $watchlist,
        private GoogleSheet $sheet,
    ) {}

    public function handle(string $text): void
    {
        [$command, $argument] = array_pad(explode(' ', trim($text), 2), 2, '');
        $command = strtolower(explode('@', $command)[0]);

        match ($command) {
            '/rachats' => $this->pipeline(),
            '/fouiller' => $this->onDemand->dig($argument),
            '/surveiller' => $argument === '' ? $this->bot->send($this->watchlistSummary()) : $this->onDemand->watch($argument),
            '/criteres' => $this->bot->send($this->criteria()),
            '/budget' => $this->bot->send($this->spending()),
            default => $this->bot->send($this->help()),
        };
    }

    public function help(): string
    {
        return implode("\n", [
            '<b>Lucan Rachats</b>',
            'Alertes et résumés de la veille Rachat. Boutons sous chaque cible : Étudier, Fouiller, Suivre, Pas intéressé, Voir la fiche.',
            '',
            '/rachats — pipeline en cours',
            '/fouiller Comolive — fouiller une société (nom, SIREN ou n° de cible)',
            '/surveiller 612680272 — ajouter une société à la surveillance',
            '/criteres — critères en vigueur',
            '/budget — dépense IA du mois',
        ]);
    }

    private function pipeline(): void
    {
        $scored = AcquisitionTarget::forSale()->whereNotNull('score');
        $counts = (clone $scored)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $followed = (clone $scored)->whereIn('status', ['a_etudier', 'suivi', 'offre_deposee'])->orderByDesc('score')->limit(10)->get();
        $new = (clone $scored)->where('status', 'nouveau')->orderByDesc('score')->limit(5)->get();

        $lines = ['<b>Pipeline Rachats</b> · '.collect(SheetExport::STATUS_LABELS)->map(fn ($label, $status) => "{$label} ".($counts[$status] ?? 0))->implode(' · ')];
        if ($followed->isNotEmpty()) {
            $lines[] = "\n<b>À étudier, suivies, offres</b>";
            $lines = [...$lines, ...$followed->map(fn ($t) => '• '.Telegram::e(SheetExport::STATUS_LABELS[$t->status]).' · '.$this->alerts->line($t))];
        }
        $lines[] = "\n<b>Meilleures nouvelles</b>";
        $lines = [...$lines, ...($new->isEmpty() ? ['(aucune)'] : $new->map(fn ($t) => '• '.$this->alerts->line($t)))];
        if ($this->sheet->connected() && ($id = Setting::get('rachats.google.sheet_id'))) {
            $lines[] = "\nGoogle Sheet : ".$this->sheet->url($id);
        }

        $this->bot->send(implode("\n", $lines), RachatsBot::cardButtons($followed->concat($new)));
    }

    private function criteria(): string
    {
        $c = config('veille_entreprises');
        $f = $c['financement'];
        $money = Alerts::money(...);

        return implode("\n", [
            '<b>Critères en vigueur</b>',
            '• Analysées : seulement les entreprises à vendre ou à reprendre (procédures collectives, conciliations, offres AJ/MJ, annonces de cession).',
            '• EBE minimum : '.$money($c['ebe_min']).' ; secteur « autre » : écartée si le dernier EBE connu est sous '.$money($c['ebe_min_autre']).'.',
            '• Apport : '.$money($c['apport']['min']).' à '.$money($c['apport']['max'])." ; « limite » jusqu'à +{$f['marge_limite']} %.",
            "• Dette : au plus {$f['multiple_ebe_max']} × EBE, sur {$f['duree_annees']} ans à {$f['taux']} %, annuité ≤ {$f['part_annuite']} % de l'EBE après IS.",
            '• Zones : prioritaires '.implode(', ', $c['zones']['prioritaires']).' ; secondaires '.implode(', ', $c['zones']['secondaires']).' ; hors zone gardée en '.implode(' et ', $c['secteurs_hors_zone']).'.',
            '• Secteurs : '.collect($c['secteurs'])->pluck('libelle')->implode(', ').' ; restauration exclue.',
            '• Fouille : CA ≥ '.$money($c['fouille']['ca_min'])." (ou 10 salariés), {$c['fouille']['max_par_mois']} par mois, ".number_format($c['fouille']['max_usd'], 2, ',', ' ').' $ au plus chacune.',
            '• Note : '.collect($c['poids'])->map(fn ($p, $k) => str_replace('_', ' ', $k)." {$p}")->implode(', ').' ; plafond '.$c['notation']['plafond_sans_chiffres'].' sans EBE ni CA.',
            "• Alertes : en difficulté ≥ {$c['alertes']['score_min_difficulte']}/100 avec date limite d'offre ; fouille ≥ ".$money($c['alertes']['fouille_ebe_min'])." en zone {$c['alertes']['fouille_zone']} ; toute publication sur une société surveillée.",
            '• Budget IA : '.number_format($c['max_usd_par_mois'], 2, ',', ' ').' $ par mois, fouilles comprises.',
        ]);
    }

    private function spending(): string
    {
        $spent = $this->budget->spentThisMonth();
        $max = (float) config('veille_entreprises.max_usd_par_mois');

        return implode("\n", array_filter([
            '<b>Budget IA de '.now()->locale('fr')->translatedFormat('F Y').'</b>',
            number_format($spent, 2, ',', ' ').' $ dépensés sur '.number_format($max, 2, ',', ' ').' $ ('.($max > 0 ? round($spent / $max * 100) : 0).' %).',
            'Fouilles : '.$this->digger->countThisMonth().' sur '.config('veille_entreprises.fouille.max_par_mois').'.',
            Setting::get('rachats.budget.pause') === now()->format('Y-m') ? '⏸ Veille en pause jusqu\'au 1er du mois.' : null,
        ]));
    }

    private function watchlistSummary(): string
    {
        return count($this->watchlist->all())." sociétés surveillées (liste dans l'onglet « Surveillance » de la Google Sheet).\nPour en ajouter une : /surveiller nom ou SIREN.";
    }
}
