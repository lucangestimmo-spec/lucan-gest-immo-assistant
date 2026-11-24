<?php

namespace App\Agents\Tools;

use App\Mailbox\ComposeFlow;
use App\Models\InboxMessage;
use RuntimeException;

/**
 * Nouveau mail écrit à la demande de Guillaume. La préparation (destinataire, pièces jointes,
 * garde-fou, aperçu) est faite par ComposeFlow ; rien ne part sans le clic sur « ✅ Envoyer ».
 */
class ComposeMail extends Tool
{
    private ?InboxMessage $request = null;

    public function __construct(private ComposeFlow $flow) {}

    /** Message Telegram de Guillaume qui contient la demande (pour ses pièces jointes). */
    public function forMessage(InboxMessage $request): self
    {
        $this->request = $request;

        return $this;
    }

    public function name(): string
    {
        return 'compose_mail';
    }

    public function description(): string
    {
        return "Prépare un nouveau mail au nom de Guillaume et lui en montre l'aperçu (De, À, Objet, Corps, pièces jointes) avec un bouton ✅ Envoyer. "
            ."L'outil retrouve seul l'adresse du destinataire et rattache seul le fichier que Guillaume vient d'envoyer sur Telegram. "
            ."Si plusieurs contacts ou fichiers correspondent, ou si aucun contact n'est trouvé, l'outil pose lui-même la question à Guillaume : n'invente jamais d'adresse. "
            ."Ne dis jamais qu'un fichier est joint si le résultat de l'outil ne le liste pas.";
    }

    protected function properties(): array
    {
        return [
            'destinataire' => ['type' => 'string', 'description' => "Nom de la personne seulement (« Eva », « Quentin Doremus ») ou son adresse mail. Pas de précisions ici : mets-les dans « contexte »."],
            'contexte' => ['type' => 'string', 'description' => "Précisions pour la reconnaître : société, agence, ville (« agence d'Orange »)."],
            'consigne' => ['type' => 'string', 'description' => 'Ce que le mail doit dire ou demander, avec tous les détails donnés par Guillaume.'],
            'objet' => ['type' => 'string', 'description' => 'Objet souhaité, si Guillaume en donne un.'],
            'boite' => ['type' => 'string', 'enum' => array_keys((array) config('mailboxes.boxes')), 'description' => "Boîte d'envoi, seulement si Guillaume la précise."],
            'pieces_jointes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => "Numéros de fichiers (« F12 ») à joindre, seulement si Guillaume désigne un fichier précis. Sinon laisse vide : l'outil trouve le fichier."],
        ];
    }

    protected function required(): array
    {
        return ['destinataire', 'consigne'];
    }

    public function handle(array $input): string
    {
        if (! $this->request) {
            throw new RuntimeException('compose_mail appelé sans message Telegram de référence.');
        }

        return $this->flow->start($this->request, $input);
    }
}
