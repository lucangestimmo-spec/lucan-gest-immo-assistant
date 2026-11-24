<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Support\Carbon;

/**
 * Toutes les modifications de tâches passent ici (boutons, outils du Chef, réponses en attente),
 * pour que les règles de rigueur soient appliquées partout de la même façon.
 */
class TaskActions
{
    public function create(string $title, ?string $date = null, ?string $time = null, ?int $dossierId = null, ?string $notes = null): Task
    {
        [$due, $hasTime] = $this->dueAt($date, $time);

        $task = Task::create([
            'title' => $title,
            'notes' => $notes,
            'dossier_id' => $dossierId,
            'due_at' => $due,
            'has_time' => $hasTime,
            // Une heure précise donne un rappel à l'heure dite, en plus de l'échelle de relance.
            'remind_at' => $hasTime ? $due : null,
            'ladder_start_at' => now(),
        ]);
        $task->log('creee');

        return $task;
    }

    public function done(Task $task): string
    {
        $task->update(['status' => 'faite', 'completed_at' => now(), 'remind_at' => null]);
        $task->log('faite');

        return 'Faite : '.Telegram::e($task->label());
    }

    /** Reporter exige une nouvelle date. */
    public function postpone(Task $task, string $date, ?string $time = null): string
    {
        [$due, $hasTime] = $this->dueAt($date, $time);

        $task->update([
            'due_at' => $due,
            'has_time' => $hasTime,
            'remind_at' => $hasTime ? $due : null,
            'status' => 'ouverte',
            'relance_step' => null,
            'ladder_start_at' => now(),
            'postpone_count' => $task->postpone_count + 1,
        ]);
        $task->log('reportee', ['to' => $due?->toDateTimeString()]);

        $message = 'Reportée : '.Telegram::e($task->label());
        $limit = (int) config('assistant.postpone_alert_after');
        if ($task->postpone_count >= $limit) {
            $message .= "\n\nC'est le {$task->postpone_count}e report. On la découpe en étapes plus petites, ou tu la délègues ?";
        }

        return $message;
    }

    /** Rappel ponctuel dans X minutes, sans toucher à l'échéance. */
    public function snooze(Task $task, int $minutes): string
    {
        $task->update(['remind_at' => now()->addMinutes($minutes)]);
        $task->log('rappel_programme', ['minutes' => $minutes]);

        return "Je te la remets dans {$minutes} min : ".Telegram::e($task->label());
    }

    /** Abandonner exige une raison. */
    public function drop(Task $task, string $reason): string
    {
        $task->update(['status' => 'abandonnee', 'abandon_reason' => $reason, 'remind_at' => null]);
        $task->log('abandonnee', ['reason' => $reason]);

        return 'Abandonnée : '.Telegram::e($task->label());
    }

    /** @return array{0: ?Carbon, 1: bool} */
    public function dueAt(?string $date, ?string $time): array
    {
        if (! $date || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return [null, false];
        }

        $due = Carbon::createFromFormat('Y-m-d', $date)->startOfDay();

        if ($time && preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m)) {
            return [$due->setTime((int) $m[1], (int) $m[2]), true];
        }

        return [$due, false];
    }
}
