<?php

namespace App\Agents\Tools;

use App\Models\Dossier;

class UpsertDossier extends Tool
{
    public function name(): string
    {
        return 'upsert_dossier';
    }

    public function description(): string
    {
        return "Crée un dossier (opération immobilière, projet SaaS, partenariat) ou ajoute une note datée à un dossier existant. Utilise-le pour tout point d'avancement que Guillaume donne sur un dossier.";
    }

    protected function properties(): array
    {
        return [
            'name' => ['type' => 'string', 'description' => 'Nom du dossier, ex. « Construction Pernes ».'],
            'type' => ['type' => 'string', 'enum' => ['operation_immo', 'saas', 'partenariat', 'autre']],
            'status' => ['type' => 'string', 'description' => 'Nouveau statut, si Guillaume en donne un.'],
            'note' => ['type' => 'string', 'description' => "Point d'avancement à ajouter."],
        ];
    }

    protected function required(): array
    {
        return ['name'];
    }

    public function handle(array $input): string
    {
        $dossier = Dossier::where('name', 'like', '%'.$input['name'].'%')->first()
            ?? Dossier::create(['name' => $input['name'], 'type' => $input['type'] ?? null]);

        if (! empty($input['status'])) {
            $dossier->status = $input['status'];
        }
        if (! empty($input['note'])) {
            $dossier->notes = trim(($dossier->notes ?? '')."\n".now()->format('d/m/Y H:i').' — '.$input['note']);
        }
        $dossier->save();

        return "Dossier #{$dossier->id} {$dossier->name} à jour ({$dossier->status}).";
    }
}
