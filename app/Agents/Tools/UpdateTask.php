<?php

namespace App\Agents\Tools;

use App\Models\Task;
use App\Services\TaskActions;

class UpdateTask extends Tool
{
    public function __construct(private TaskActions $actions) {}

    public function name(): string
    {
        return 'update_task';
    }

    public function description(): string
    {
        return "Change le statut d'une tâche : done (faite), postpone (reportée, nouvelle date obligatoire), drop (abandonnée, raison obligatoire). Si la date ou la raison manque, demande-la à Guillaume au lieu d'inventer.";
    }

    protected function properties(): array
    {
        return [
            'task_id' => ['type' => 'integer'],
            'action' => ['type' => 'string', 'enum' => ['done', 'postpone', 'drop']],
            'new_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, obligatoire pour postpone.'],
            'new_time' => ['type' => 'string', 'description' => 'HH:MM, optionnel.'],
            'reason' => ['type' => 'string', 'description' => 'Obligatoire pour drop.'],
        ];
    }

    protected function required(): array
    {
        return ['task_id', 'action'];
    }

    public function handle(array $input): string
    {
        $task = Task::find($input['task_id']);
        if (! $task) {
            return "Tâche #{$input['task_id']} introuvable.";
        }

        $result = match ($input['action']) {
            'done' => $this->actions->done($task),
            'postpone' => empty($input['new_date'])
                ? 'Refusé : un report exige une nouvelle date. Demande-la.'
                : $this->actions->postpone($task, $input['new_date'], $input['new_time'] ?? null),
            'drop' => empty($input['reason'])
                ? 'Refusé : un abandon exige une raison. Demande-la.'
                : $this->actions->drop($task, $input['reason']),
            default => 'Action inconnue.',
        };

        // Les actions renvoient du HTML pour Telegram ; le modèle lit du texte brut.
        return html_entity_decode(strip_tags($result), ENT_QUOTES, 'UTF-8');
    }
}
