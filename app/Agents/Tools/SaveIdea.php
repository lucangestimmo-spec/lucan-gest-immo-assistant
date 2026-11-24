<?php

namespace App\Agents\Tools;

use App\Jobs\EvaluateIdea;
use App\Models\Idea;

class SaveIdea extends Tool
{
    public function __construct(private ?int $inboxMessageId = null) {}

    public function name(): string
    {
        return 'save_idea';
    }

    public function description(): string
    {
        return "Enregistre une idée (projet, business, amélioration, opportunité). Garde le contenu complet dans les mots de Guillaume. L'évaluation stratégique est lancée automatiquement ensuite.";
    }

    protected function properties(): array
    {
        return [
            'content' => ['type' => 'string', 'description' => "Texte intégral de l'idée, sans résumé."],
            'title' => ['type' => 'string', 'description' => 'Titre court (6 mots max).'],
        ];
    }

    protected function required(): array
    {
        return ['content', 'title'];
    }

    public function handle(array $input): string
    {
        $idea = Idea::create([
            'inbox_message_id' => $this->inboxMessageId,
            'content' => $input['content'],
            'title' => $input['title'] ?? null,
        ]);

        EvaluateIdea::dispatch($idea);

        return "Idée #{$idea->id} enregistrée. Évaluation stratégique en cours, elle arrivera dans un message séparé.";
    }
}
