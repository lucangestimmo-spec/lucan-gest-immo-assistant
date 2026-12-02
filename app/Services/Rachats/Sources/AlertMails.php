<?php

namespace App\Services\Rachats\Sources;

use App\Mailbox\ImapException;
use App\Mailbox\MimeParser;
use App\Mailbox\ReaderMailbox;
use App\Services\Claude;
use Illuminate\Support\Carbon;

/**
 * Alertes des sites de cession (CessionPME, Fusacq, Actify, Transentreprise…) classées par l'agent
 * mails du Mac dans le libellé « Agent/Veille cessions », lues en lecture seule dans chaque boîte.
 * Les annonces sont extraites du texte du mail par le petit modèle.
 */
class AlertMails
{
    public function __construct(private Claude $claude) {}

    /**
     * Mails du libellé reçus dans cette boîte depuis cette date, sauf les réponses et transferts
     * (échanges avec un intermédiaire). Libellé absent de la boîte : aucun mail.
     *
     * @param  list<string>  $knownMessageIds  déjà traités : ni relus, ni renvoyés
     * @return list<array{box: string, message_id: string, from: string, subject: string, received_at: string, text: string}>
     *
     * @throws ImapException boîte injoignable
     */
    public function newMails(string $box, Carbon $since, array $knownMessageIds = []): array
    {
        $mailbox = ReaderMailbox::forBox($box);
        $mailbox->connect();
        $mails = [];

        try {
            try {
                $mailbox->examine((string) config('veille_entreprises.sources.mails.libelle'));
            } catch (ImapException) {
                return [];
            }
            foreach ($mailbox->fetchMeta($mailbox->searchSince($since)) as $meta) {
                $headers = MimeParser::parse($meta['headers']."\r\n\r\n");
                $messageId = (string) $headers->messageId();
                $subject = (string) $headers->header('subject');
                $from = (string) ($headers->from()['email'] ?? '');
                if ($messageId === '' || in_array($messageId, $knownMessageIds, true) || self::isReply($subject) || self::isExcludedSender($from)) {
                    continue;
                }
                $knownMessageIds[] = $messageId;
                $mails[] = [
                    'box' => $box,
                    'message_id' => $messageId,
                    'from' => $from,
                    'subject' => $subject,
                    'received_at' => (string) $headers->header('date'),
                    'text' => MimeParser::parse($mailbox->fetchRaw($meta['uid']))->text,
                ];
            }
        } finally {
            $mailbox->logout();
        }

        return $mails;
    }

    /** Expéditeur exclu de la veille (domaine ou sous-domaine de la liste) : le mail n'est pas lu. */
    public static function isExcludedSender(string $email): bool
    {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

        return $domain !== '' && collect((array) config('veille_entreprises.sources.mails.expediteurs_exclus'))
            ->contains(fn (string $excluded) => $domain === $excluded || str_ends_with($domain, '.'.$excluded));
    }

    public static function isReply(string $subject): bool
    {
        return preg_match('/^\s*(re|tr|fwd?)\s*:/iu', $subject) === 1;
    }

    /**
     * Annonces de cession ou de reprise contenues dans le mail (aucune pour une lettre d'information).
     *
     * @return list<array<string, mixed>>
     */
    public function listings(array $mail): array
    {
        $text = mb_substr((string) $mail['text'], 0, (int) config('veille_entreprises.sources.mails.max_caracteres'));
        $result = $this->claude->json(
            'rachats-annonces',
            config('assistant.anthropic.model_fast'),
            $this->system(),
            "Expéditeur : {$mail['from']}\nObjet : {$mail['subject']}\n\n{$text}",
            // Une alerte peut contenir une vingtaine d'annonces : 4 000 tokens ne suffisaient pas (02/12).
            16000,
        );

        return array_values(array_filter((array) ($result['annonces'] ?? []), 'is_array'));
    }

    private function system(): string
    {
        return <<<'PROMPT'
Tu lis un mail d'alerte d'un site d'annonces de cession d'entreprises (CessionPME, Fusacq, Actify, Transentreprise, Bpifrance…) et tu en extrais chaque annonce d'entreprise ou de fonds à reprendre.
Ignore tout le reste : webinars, formations, articles, annuaire d'experts, publicités, liens « voir les nouvelles annonces » sans annonce détaillée. Une lettre d'information sans annonce donne une liste vide.
N'invente rien : un champ absent vaut null. Montants en euros entiers (« 14000 k€ » → 14000000). Dates au format AAAA-MM-JJ.

Format :
{"annonces": [{
  "titre": "intitulé de l'annonce",
  "type": "a_vendre" ou "difficulte" (procédure collective, redressement, liquidation, plan de cession, société en difficulté),
  "activite": "activité en quelques mots",
  "departement": "numéro à 2 ou 3 caractères, ou null",
  "region": "région citée, ou null",
  "ca": entier ou null,
  "ebe": entier ou null,
  "resultat_net": entier ou null,
  "prix": entier ou null,
  "effectif": entier ou null,
  "reference": "référence de l'annonce sur le site, ou null",
  "url": "lien de l'annonce tel qu'il figure dans le mail, ou null",
  "date_limite": "date limite pour se positionner ou déposer une offre, ou null",
  "intermediaire": "cabinet, administrateur ou contact cité, ou null",
  "siren": "SIREN à 9 chiffres s'il figure, ou null"
}]}
PROMPT;
    }
}
