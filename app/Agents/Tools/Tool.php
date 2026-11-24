<?php

namespace App\Agents\Tools;

/**
 * Un outil que le modèle peut appeler. handle() renvoie un texte court lu par le modèle.
 */
abstract class Tool
{
    abstract public function name(): string;

    abstract public function description(): string;

    /** Schéma JSON des paramètres (sans la clé « type: object »). */
    abstract protected function properties(): array;

    protected function required(): array
    {
        return [];
    }

    abstract public function handle(array $input): string;

    public function definition(): array
    {
        $properties = $this->properties();

        return [
            'name' => $this->name(),
            'description' => $this->description(),
            'input_schema' => [
                'type' => 'object',
                'properties' => $properties ?: (object) [],
                'required' => $this->required(),
            ],
        ];
    }
}
