<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Support\Carbon;

/**
 * Échelle de relance : une tâche ouverte est relancée jusqu'à Fait, Reportée ou Abandonnée.
 *
 *   veille 18 h   rappel préventif
 *   jour J 17 h   « As-tu fait X ? »  (ou 1 h après l'heure prévue si elle est plus tardive)
 *   J+1  9 h      en retard
 *   J+3  9 h      reporter ou abandonner ?
 *   J+7  9 h      passe en « bloquée », remonte dans la revue du vendredi
 *
 * Si le serveur a été coupé, seul le palier le plus récent est envoyé (pas de rafale).
 * Les paliers antérieurs à la création ou au dernier report sont ignorés.
 */
class RelanceService
{
    public function __construct(private Telegram $telegram) {}

    public function run(?Carbon $now = null): int
    {
        $now ??= now();
        if ($this->isQuiet($now)) {
            return 0;
        }

        $sent = 0;
        foreach (Task::open()->get() as $task) {
            // 1. Rappel ponctuel (heure précise ou « +1 h »).
            if ($task->remind_at && $task->remind_at->lte($now)) {
                $this->telegram->send('Rappel : '.Telegram::e($task->label()), Telegram::taskButtons($task));
                $task->update(['remind_at' => null] + $this->counters($task, $now));
                $task->log('rappel');
                $sent++;

                continue;
            }

            // 2. Échelle de relance des tâches datées.
            $step = $this->dueStep($task, $now);
            if (! $step) {
                continue;
            }

            [$key, $text] = $step;
            $updates = ['relance_step' => $key] + $this->counters($task, $now);
            if ($key === 'j7') {
                $updates['status'] = 'bloquee';
            }
            $task->update($updates);
            $task->log('relance', ['step' => $key]);

            $this->telegram->send($text, $key === 'veille' ? null : Telegram::taskButtons($task));
            $sent++;
        }

        return $sent;
    }

    /** @return array{0: string, 1: string}|null */
    public function dueStep(Task $task, Carbon $now): ?array
    {
        if (! $task->due_at) {
            return null;
        }

        $steps = $this->steps($task);
        $keys = array_keys($steps);
        $lastIndex = $task->relance_step ? array_search($task->relance_step, $keys, true) : -1;
        $start = $task->ladder_start_at ?? $task->created_at;

        $chosen = null;
        foreach ($keys as $index => $key) {
            [$at] = $steps[$key];
            if ($index > $lastIndex && $at->lte($now) && $at->gte($start)) {
                $chosen = $key; // on garde le plus récent palier atteint
            }
        }

        if ($chosen === null) {
            return null;
        }

        return [$chosen, $steps[$chosen][1]];
    }

    /** @return array<string, array{0: Carbon, 1: string}> */
    public function steps(Task $task): array
    {
        $day = $task->due_at->copy()->startOfDay();
        $label = Telegram::e($task->label());
        $cfg = config('assistant.relance');

        $jour = $this->at($day, $cfg['jour_at']);
        if ($task->has_time && $task->due_at->copy()->addHour()->gt($jour)) {
            $jour = $task->due_at->copy()->addHour();
        }

        return [
            'veille' => [$this->at($day->copy()->subDay(), $cfg['veille_at']), "Demain : {$label}"],
            'jour' => [$jour, "As-tu fait : {$label} ?"],
            'j1' => [$this->at($day->copy()->addDay(), $cfg['retard_at']), "En retard : {$label}\nC'est fait ?"],
            'j3' => [$this->at($day->copy()->addDays(3), $cfg['retard_at']), "Toujours ouverte après 3 jours : {$label}\nOn la fait, on la reporte ou on l'abandonne ?"],
            'j7' => [$this->at($day->copy()->addDays(7), $cfg['retard_at']), "Bloquée depuis 7 jours : {$label}\nElle passe en tête de la revue de vendredi."],
        ];
    }

    public function isQuiet(Carbon $now): bool
    {
        $start = $this->at($now->copy()->startOfDay(), config('assistant.quiet_hours.start'));
        $end = $this->at($now->copy()->startOfDay(), config('assistant.quiet_hours.end'));

        return $now->gte($start) || $now->lt($end);
    }

    private function at(Carbon $day, string $hhmm): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $day->copy()->setTime($h, $m);
    }

    private function counters(Task $task, Carbon $now): array
    {
        return ['relance_count' => $task->relance_count + 1, 'last_relance_at' => $now];
    }
}
