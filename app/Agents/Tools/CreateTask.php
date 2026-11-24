<?php

namespace App\Agents\Tools;

use App\Models\Dossier;
use App\Services\TaskActions;

class CreateTask extends Tool
{
    public function __construct(private TaskActions $actions) {}

    public function name(): string
    {
        return 'create_task';
    }

    public function description(): string
    {
        return "Crée une tâche ou un rappel. Convertis les dates relatives (demain, jeudi, dans 2 semaines) en date absolue à partir de la date du jour fournie. Ne mets une heure que si Guillaume en donne une.";
    }

    protected function properties(): array
    {
        return [
            'title' => ['type' => 'string', 'description' => 'Action à faire, commençant par un verbe.'],
            'due_date' => ['type' => 'string', 'description' => 'Échéance au format YYYY-MM-DD, si une date est donnée.'],
            'due_time' => ['type' => 'string', 'description' => 'Heure au format HH:MM, si une heure est donnée.'],
            'dossier' => ['type' => 'string', 'description' => 'Nom du dossier ou projet concerné, si évident.'],
            'notes' => ['type' => 'string', 'description' => 'Détails utiles (numéro, contexte).'],
        ];
    }

    protected function required(): array
    {
        return ['title'];
    }

    public function handle(array $input): string
    {
        $dossierId = null;
        if (! empty($input['dossier'])) {
            $dossierId = Dossier::where('name', 'like', '%'.$input['dossier'].'%')->value('id');
        }

        $task = $this->actions->create(
            $input['title'],
            $input['due_date'] ?? null,
            $input['due_time'] ?? null,
            $dossierId,
            $input['notes'] ?? null,
        );

        return 'Tâche créée : '.$task->label().($task->due_at ? '' : ' (sans date : elle sera revue vendredi)');
    }
}
