<?php

namespace App\Services\Brief\Sources;

use App\Models\Task;
use App\Services\Brief\BriefPart;
use App\Services\Telegram;
use Illuminate\Support\Carbon;

/** Section 1 : tâches du jour, en retard (« J+3 ») et bloquées, comme le point du jour. */
class TasksSource
{
    public function collect(Carbon $now): BriefPart
    {
        $today = $now->copy()->startOfDay();
        $part = new BriefPart;

        $dueToday = Task::open()->whereBetween('due_at', [$today, $today->copy()->endOfDay()])->orderBy('due_at')->get();
        $overdue = Task::where('status', 'ouverte')->whereNotNull('due_at')->where('due_at', '<', $today)->orderBy('due_at')->get();
        $blocked = Task::where('status', 'bloquee')->orderBy('id')->get();

        if ($dueToday->isNotEmpty()) {
            $part->add(1, "Aujourd'hui")->addMany(1, $dueToday->map(fn (Task $t) => '• '.Telegram::e($t->label()))->all());
        }
        if ($overdue->isNotEmpty()) {
            $part->add(1, 'En retard')->addMany(1, $overdue->map(function (Task $t) use ($today) {
                $late = (int) $t->due_at->copy()->startOfDay()->diffInDays($today);

                return '• '.Telegram::e("#{$t->id} {$t->title}")." (J+{$late})";
            })->all());
        }
        if ($blocked->isNotEmpty()) {
            $part->add(1, 'Bloquées')->addMany(1, $blocked->map(fn (Task $t) => '• '.Telegram::e($t->label()))->all());
        }

        return $part;
    }
}
