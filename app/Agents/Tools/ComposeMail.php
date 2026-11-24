<?php

namespace App\Agents\Tools;

use App\Agents\MailAgent;
use App\Mailbox\ContactFinder;
use App\Mailbox\MailActions;
use App\Models\MailMessage;
use Illuminate\Support\Str;

/**
 * Nouveau mail écrit à la demande de Guillaume : l'assistant retrouve l'adresse,
 * rédige, puis présente le mail sur Telegram avec Envoyer / Corriger.
 * Rien ne part sans le clic sur « Envoyer ».
 */
class ComposeMail extends Tool
{
    public function __construct(private ContactFinder $contacts, private MailAgent $agent, private MailActions $actions) {}

    public function name(): string
    {
        return 'compose_mail';
    }

    public function description(): string
    {
        return "Prépare un nouveau mail à envoyer au nom de Guillaume et le lui présente pour validation. Donne le nom ou l'adresse du destinataire et la consigne (ce que le mail doit dire ou demander). Si plusieurs contacts correspondent, l'outil renvoie la liste : demande alors à Guillaume lequel, puis rappelle l'outil avec l'adresse exacte.";
    }

    protected function properties(): array
    {
        return [
            'destinataire' => ['type' => 'string', 'description' => 'Nom (« Quentin Doremus ») ou adresse mail du destinataire.'],
            'consigne' => ['type' => 'string', 'description' => 'Ce que le mail doit dire ou demander, avec tous les détails donnés par Guillaume.'],
            'objet' => ['type' => 'string', 'description' => 'Objet souhaité, si Guillaume en donne un.'],
            'boite' => ['type' => 'string', 'enum' => array_keys((array) config('mailboxes.boxes')), 'description' => "Boîte d'envoi, seulement si Guillaume la précise."],
        ];
    }

    protected function required(): array
    {
        return ['destinataire', 'consigne'];
    }

    public function handle(array $input): string
    {
        $candidates = $this->contacts->find((string) $input['destinataire']);

        if ($candidates === []) {
            return "Aucun contact trouvé pour « {$input['destinataire']} » dans les mails des 3 boîtes. Demande son adresse mail à Guillaume.";
        }

        if (count($candidates) > 1 && ! filter_var($input['destinataire'], FILTER_VALIDATE_EMAIL)) {
            $first = $candidates[0];
            $second = $candidates[1];
            // Un contact nettement plus fréquent que les autres est retenu d'office.
            if ($first['count'] < 3 * max(1, $second['count'])) {
                $list = collect($candidates)->map(fn ($c) => "- {$c['name']} <{$c['email']}> ({$c['count']} mails, dernier le {$c['last']})")->implode("\n");

                return "Plusieurs contacts possibles :\n{$list}\nDemande à Guillaume lequel, puis rappelle compose_mail avec l'adresse exacte.";
            }
        }

        $contact = $candidates[0];
        $box = $input['boite'] ?? $contact['box'];
        if (! config("mailboxes.boxes.{$box}")) {
            $box = (string) array_key_first((array) config('mailboxes.boxes'));
        }

        $mail = MailMessage::create([
            'message_id' => 'sortant-'.Str::uuid().'@assistant.lucan',
            'direction' => 'sortant',
            'box' => $box,
            'seen_in' => [],
            'from_email' => $contact['email'],   // pour un mail sortant : le destinataire
            'from_name' => $contact['name'] ?: null,
            'subject' => $input['objet'] ?? null,
            'received_at' => now(),
            'body_text' => (string) $input['consigne'],
            'category' => 'nouveau_mail',
            'needs_reply' => true,
            'reply_channel' => 'email',
            'status' => 'analyse',
        ]);

        $this->agent->draft($mail);
        $this->actions->present($mail);

        $to = $contact['name'] ? "{$contact['name']} <{$contact['email']}>" : $contact['email'];

        return "Mail #{$mail->id} pour {$to} rédigé et présenté à Guillaume avec les boutons Envoyer / Corriger (depuis ".config("mailboxes.boxes.{$box}.address")."). Confirme-le-lui en une ligne, sans recopier le mail.";
    }
}
