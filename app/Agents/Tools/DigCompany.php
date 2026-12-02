<?php

namespace App\Agents\Tools;

use App\Services\Rachats\OnDemand;

/** Transmet à l'agent Veille Rachat une société à fouiller ; le résultat arrive sur le bot Lucan Rachats. */
class DigCompany extends Tool
{
    public function __construct(private OnDemand $onDemand) {}

    public function name(): string
    {
        return 'fouiller_societe';
    }

    public function description(): string
    {
        return "Transmet à l'agent Veille Rachat une société que Guillaume veut racheter ou étudier (« fouille cette société ») : EBE estimé, finances, dirigeants. Coûte jusqu'à 0,50 \$. Le résultat arrive sur le bot Lucan Rachats.";
    }

    protected function properties(): array
    {
        return [
            'societe' => ['type' => 'string', 'description' => 'Nom de la société ou SIREN à 9 chiffres.'],
        ];
    }

    protected function required(): array
    {
        return ['societe'];
    }

    public function handle(array $input): string
    {
        return $this->onDemand->dig((string) $input['societe']);
    }
}
