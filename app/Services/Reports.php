<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Idea;
use App\Models\StrategyVersion;
use App\Models\Task;
use App\Services\Brief\MorningBrief;
use Illuminate\Support\Collection;

/** Textes du brief du matin (MorningBrief), de la revue hebdo et des commandes de consultation. */
class Reports
{
    public function __construct(private MorningBrief $brief) {}

    /** Brief du matin, le même texte que l'envoi de 7 h 30 (/jour). */
    public function dailyBrief(): string
    {
        return $this->brief->render();
    }

    public function weeklyReview(): string
    {
        $weekStart = now()->startOfWeek();

        $done = Task::where('status', 'faite')->where('completed_at', '>=', $weekStart)->get();
        $overdue = Task::where('status', 'ouverte')->whereNotNull('due_at')->where('due_at', '<', now()->startOfDay())->get();
        $blocked = Task::where('status', 'bloquee')->get();
        $undated = Task::where('status', 'ouverte')->whereNull('due_at')->get();
        $ideas = Idea::where('created_at', '>=', $weekStart)->orderByDesc('score')->get();

        $lines = ['<b>Revue de la semaine</b>'];
        $lines[] = $this->section('Bloquées, à trancher en premier', $blocked);
        $lines[] = $this->section('En retard', $overdue);
        $lines[] = $this->section('Sans date, toujours utiles ?', $undated);
        $lines[] = $this->section('Faites cette semaine', $done);
        if ($ideas->isNotEmpty()) {
            $lines[] = "<b>Idées de la semaine</b>\n".$ideas->map(fn ($i) => '• '.Telegram::e($i->label()))->implode("\n");
        }

        return implode("\n\n", array_filter($lines));
    }

    public function openTasks(): string
    {
        $tasks = Task::open()->orderByRaw('due_at is null')->orderBy('due_at')->get();

        return $tasks->isEmpty()
            ? 'Aucune tâche ouverte.'
            : "<b>Tâches ouvertes ({$tasks->count()})</b>\n".$tasks->map(fn ($t) => '• '.Telegram::e($t->label()).($t->status === 'bloquee' ? ' (bloquée)' : ''))->implode("\n");
    }

    public function recentIdeas(int $limit = 10): string
    {
        $ideas = Idea::latest()->limit($limit)->get();

        return $ideas->isEmpty()
            ? 'Aucune idée enregistrée pour le moment.'
            : "<b>Dernières idées</b>\n".$ideas->map(fn ($i) => '• '.Telegram::e($i->label()))->implode("\n");
    }

    public function strategy(): string
    {
        $active = StrategyVersion::active();

        return $active
            ? "<b>Stratégie v{$active->version}</b> (validée le {$active->validated_at?->translatedFormat('d/m/Y')})\n\n".Telegram::e($active->content)
            : 'Pas encore de stratégie. Lance /strategie_init : je te pose 10 questions et je rédige la version 1.';
    }

    public function assets(): string
    {
        $assets = Asset::orderBy('type')->get();

        return $assets->isEmpty()
            ? 'Inventaire des actifs vide.'
            : "<b>Tes actifs ({$assets->count()})</b>\n".$assets->map(fn ($a) => '• '.Telegram::e("{$a->name} ({$a->type})"))->implode("\n");
    }

    private function section(string $title, Collection $tasks): ?string
    {
        if ($tasks->isEmpty()) {
            return null;
        }

        return "<b>{$title}</b>\n".$tasks->map(fn ($t) => '• '.Telegram::e($t->label()))->implode("\n");
    }
}
