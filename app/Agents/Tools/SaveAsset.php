<?php

namespace App\Agents\Tools;

use App\Models\Asset;

class SaveAsset extends Tool
{
    public function name(): string
    {
        return 'save_asset';
    }

    public function description(): string
    {
        return "Ajoute à l'inventaire un actif que Guillaume a créé ou possède et qui peut resservir (outil, base de données, app, réseau, bien, structure, activité). À utiliser quand il annonce avoir terminé ou acquis quelque chose.";
    }

    protected function properties(): array
    {
        return [
            'name' => ['type' => 'string'],
            'type' => ['type' => 'string', 'enum' => ['outil', 'donnees', 'app', 'reseau', 'bien', 'structure', 'activite']],
            'description' => ['type' => 'string', 'description' => 'Ce que ça fait et ce qui est réutilisable.'],
            'origin_project' => ['type' => 'string'],
        ];
    }

    protected function required(): array
    {
        return ['name', 'type', 'description'];
    }

    public function handle(array $input): string
    {
        $asset = Asset::create([
            'name' => $input['name'],
            'type' => $input['type'],
            'description' => $input['description'] ?? null,
            'origin_project' => $input['origin_project'] ?? null,
        ]);

        return "Actif #{$asset->id} ajouté à l'inventaire : {$asset->name}.";
    }
}
