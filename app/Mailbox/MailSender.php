<?php

namespace App\Mailbox;

use App\Models\MailDraft;
use App\Models\Setting;
use RuntimeException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * SEUL point d'envoi de mail de toute l'application.
 *
 * Garde-fous :
 * - n'envoie qu'un brouillon dont c'est la dernière version, encore « proposé » ;
 * - passe le brouillon de « proposed » à « sending » de façon atomique :
 *   deux clics sur « Envoyer » ne peuvent pas envoyer deux fois ;
 * - un seul destinataire (l'expéditeur du mail d'origine ou son Reply-To) ;
 * - n'est appelé que depuis le bouton « Envoyer » de Telegram (MailActions::send).
 */
class MailSender
{
    public function send(MailDraft $draft): void
    {
        $draft->loadMissing('mail');
        if (! $draft->isSendable()) {
            throw new RuntimeException("Le brouillon #{$draft->id} n'est plus envoyable.");
        }

        $claimed = MailDraft::whereKey($draft->id)->where('status', 'proposed')->update(['status' => 'sending']);
        if ($claimed !== 1) {
            throw new RuntimeException("Le brouillon #{$draft->id} est déjà en cours d'envoi ou envoyé.");
        }

        $mail = $draft->mail;
        $box = config("mailboxes.boxes.{$mail->box}");

        try {
            if (! $box || empty($box['password'])) {
                throw new RuntimeException("Boîte d'envoi {$mail->box} non configurée.");
            }
            if (! filter_var($draft->to_email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException("Adresse du destinataire invalide : {$draft->to_email}");
            }

            $transport = new EsmtpTransport(config('mailboxes.smtp_host'), (int) config('mailboxes.smtp_port'));
            $transport->setUsername($box['address']);
            $transport->setPassword(str_replace(' ', '', $box['password']));

            $email = (new Email)
                ->from(new Address($box['address'], (string) config('mailboxes.sender_name')))
                ->to($draft->to_email)
                ->subject($draft->subject)
                ->text(self::fullBody($draft->body, $mail->box));

            // Réponse dans la même conversation Gmail (pas pour un nouveau mail). Un identifiant atypique ne bloque pas l'envoi.
            $valid = fn (string $id) => (bool) preg_match('/^[^@\s<>"]+@[^@\s<>"]+$/', $id);
            $references = array_values(array_filter(array_unique(array_merge(
                preg_split('/\s+/', trim((string) $mail->references), -1, PREG_SPLIT_NO_EMPTY),
                [$mail->message_id],
            )), $valid));
            if ($mail->direction === 'sortant') {
                $references = [];
            }
            try {
                if ($mail->direction !== 'sortant' && $valid($mail->message_id)) {
                    $email->getHeaders()->addIdHeader('In-Reply-To', $mail->message_id);
                }
                if ($references) {
                    $email->getHeaders()->addIdHeader('References', $references);
                }
            } catch (\Throwable $e) {
                $email->getHeaders()->remove('In-Reply-To');
                $email->getHeaders()->remove('References');
            }

            (new Mailer($transport))->send($email);
        } catch (\Throwable $e) {
            $draft->update(['status' => 'proposed', 'error' => $e->getMessage()]);
            throw $e;
        }

        $draft->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
        $mail->update(['status' => 'envoye']);
        MailDraft::where('mail_message_id', $mail->id)->where('id', '!=', $draft->id)->where('status', 'proposed')->update(['status' => 'superseded']);
    }

    public static function signature(string $box): string
    {
        return (string) (Setting::get("mail.signature.{$box}") ?: config('mailboxes.sender_name'));
    }

    public static function fullBody(string $body, string $box): string
    {
        return rtrim($body)."\n\n".self::signature($box);
    }
}
