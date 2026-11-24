<?php

namespace App\Agents\Tools;

use App\Models\Dossier;
use App\Models\Idea;

class SearchMemory extends Tool
{
    public function name(): string
    {
        return 'search_memory';
    }

    public function description(): string
    {
        return 'Cherche dans les idées et les dossiers déjà enregistrés. À utiliser quand Guillaume demande « qu\'est-ce que j\'avais dit sur… » ou avant d\'enregistrer une idée qui ressemble peut-être à une ancienne.';
    }

    protected function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'description' => 'Un ou deux mots-clés.'],
        ];
    }

    protected function required(): array
    {
        return ['query'];
    }

    public function handle(array $input): string
    {
        $q = '%'.$input['query'].'%';

        $ideas = Idea::where('content', 'like', $q)->orWhere('title', 'like', $q)->latest()->limit(8)->get()
            ->map(fn ($i) => 'Idée '.$i->label().' ('.$i->created_at->format('d/m/Y').') : '.str($i->content)->limit(200));

        $dossiers = Dossier::where('name', 'like', $q)->orWhere('notes', 'like', $q)->limit(5)->get()
            ->map(fn ($d) => "Dossier #{$d->id} {$d->name} [{$d->status}] : ".str($d->notes)->limit(300));

        $all = $ideas->concat($dossiers);

        return $all->isEmpty() ? 'Rien trouvé.' : $all->implode("\n");
    }
}
