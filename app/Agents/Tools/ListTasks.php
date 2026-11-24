<?php

namespace App\Agents\Tools;

use App\Models\Task;

class ListTasks extends Tool
{
    public function name(): string
    {
        return 'list_tasks';
    }

    public function description(): string
    {
        return "Liste les tâches ouvertes avec leur numéro. À utiliser avant de modifier une tâche citée par son nom, pour trouver son numéro.";
    }

    protected function properties(): array
    {
        return [
            'search' => ['type' => 'string', 'description' => 'Mot à chercher dans le titre (optionnel).'],
        ];
    }

    public function handle(array $input): string
    {
        $query = Task::open()->orderByRaw('due_at is null')->orderBy('due_at');
        if (! empty($input['search'])) {
            $query->where('title', 'like', '%'.$input['search'].'%');
        }
        $tasks = $query->limit(30)->get();

        return $tasks->isEmpty()
            ? 'Aucune tâche ouverte correspondante.'
            : $tasks->map(fn ($t) => $t->label().' ['.$t->status.']')->implode("\n");
    }
}
