<?php

namespace App\Mailbox;

use App\Agents\MailAgent;
use App\Jobs\DraftMail;
use App\Jobs\RedraftMail;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Models\Task;
use App\Services\Awaiting;
use App\Services\Telegram;
use Throwable;

/**
 * Présentation des mails sur Telegram et actions des boutons :
 *   m:{draftId}:send | fix | self | skip      (réponse par mail)
 *   m:{draftId}:done                          (texte copié dans une messagerie)
 *   v:{mailId}:draft | seen                   (mail présenté sans réponse proposée)
 */
class MailActions
{
    public function __construct(private Telegram $telegram, private MailSender $sender) {}

    public function present(MailMessage $mail): void
    {
        $mail->refresh();
        $draft = $mail->drafts()->where('status', 'proposed')->orderByDesc('version')->first();
        $e = fn ($v) => Telegram::e((string) $v);

        if ($mail->direction === 'sortant' && $draft) {
            $lines = ['<b>Nouveau mail — aperçu avant envoi</b>'.($draft->version > 1 ? " (v{$draft->version})" : '')];
            $lines = array_merge($lines, $this->previewLines($mail, $draft));
            $block = Attachments::blockReason($mail, $draft);
            $this->telegram->send(implode("\n", $lines), [
                $block
                    ? [['text' => 'Corriger', 'callback_data' => "m:{$draft->id}:fix"]]
                    : [['text' => '✅ Envoyer', 'callback_data' => "m:{$draft->id}:send"], ['text' => 'Corriger', 'callback_data' => "m:{$draft->id}:fix"]],
                [['text' => 'Annuler', 'callback_data' => "m:{$draft->id}:skip"]],
            ]);

            return;
        }

        $lines = [];
        $lines[] = ($mail->urgent ? '<b>URGENT — </b>' : '').'<b>'.$e($mail->subject ?: '(sans objet)').'</b>';
        $lines[] = 'De : '.$e($mail->sender());
        $seen = array_diff($mail->seen_in ?? [], [$mail->box]);
        $lines[] = 'Boîte : '.$e($mail->boxAddress()).($seen ? ' (aussi reçu sur '.$e(implode(', ', $seen)).')' : '');
        if ($mail->summary) {
            $lines[] = "\n".$e($mail->summary);
        }
        if ($mail->task_ids) {
            $labels = Task::whereIn('id', $mail->task_ids)->get()->map(fn ($t) => '• '.$e($t->label()))->implode("\n");
            $lines[] = "\n<b>Tâches créées</b>\n".$labels;
        }

        if (! $draft) {
            $this->telegram->send(implode("\n", $lines), [[
                ['text' => 'Rédiger une réponse', 'callback_data' => "v:{$mail->id}:draft"],
                ['text' => 'Vu', 'callback_data' => "v:{$mail->id}:seen"],
            ]]);

            return;
        }

        if ($mail->reply_channel === 'texte_a_copier') {
            $lines[] = "\n<b>Texte à copier dans la messagerie</b>".($draft->version > 1 ? " (v{$draft->version})" : '')." :";
            $lines[] = '<code>'.$e(MailAgent::preview($draft)).'</code>';
            $buttons = [[
                ['text' => 'Corriger', 'callback_data' => "m:{$draft->id}:fix"],
                ['text' => "C'est fait", 'callback_data' => "m:{$draft->id}:done"],
                ['text' => 'Ignorer', 'callback_data' => "m:{$draft->id}:skip"],
            ]];
        } else {
            $lines[] = "\n<b>Réponse proposée — aperçu avant envoi</b>".($draft->version > 1 ? " (v{$draft->version})" : '');
            $lines = array_merge($lines, $this->previewLines($mail, $draft));
            $block = Attachments::blockReason($mail, $draft);
            $buttons = [
                $block
                    ? [['text' => 'Corriger', 'callback_data' => "m:{$draft->id}:fix"]]
                    : [['text' => '✅ Envoyer', 'callback_data' => "m:{$draft->id}:send"], ['text' => 'Corriger', 'callback_data' => "m:{$draft->id}:fix"]],
                [['text' => 'Je réponds moi-même', 'callback_data' => "m:{$draft->id}:self"], ['text' => 'Ignorer', 'callback_data' => "m:{$draft->id}:skip"]],
            ];
        }

        $this->telegram->send(implode("\n", $lines), $buttons);
    }

    /**
     * Aperçu obligatoire avant tout envoi : De, À (adresse complète), Objet, Corps, 📎 pièces jointes,
     * et le blocage « ⚠️ Pièce jointe manquante » le cas échéant.
     *
     * @return list<string>
     */
    public function previewLines(MailMessage $mail, MailDraft $draft): array
    {
        $e = fn ($v) => Telegram::e((string) $v);
        $to = $draft->to_email;
        if ($mail->from_name && strtolower((string) $mail->from_email) === strtolower($to)) {
            $to = "{$mail->from_name} <{$to}>";
        }

        $lines = [
            'De : '.$e(config('mailboxes.sender_name').' <'.$mail->boxAddress().'>'),
            'À : '.$e($to),
            'Objet : '.$e($draft->subject),
            '',
            $e(MailAgent::preview($draft)),
            '',
        ];

        $files = $mail->attachments();
        if ($files->isEmpty()) {
            $lines[] = '📎 Aucune pièce jointe';
        } else {
            $lines[] = '📎 Pièces jointes ('.$files->count().') :';
            foreach ($files as $file) {
                $lines[] = '• '.$e($file->label());
            }
        }

        if ($block = Attachments::blockReason($mail, $draft)) {
            $lines[] = '';
            $lines[] = '<b>'.$e($block).'</b>';
            $lines[] = 'Envoi impossible : envoie le fichier ici pour le joindre, ou « Corriger » pour changer le texte.';
        }

        return $lines;
    }

    /** Clic sur un bouton « m:… ». Renvoie le texte de réponse, ou null pour ne rien dire. */
    public function handleDraft(int $draftId, string $action): ?string
    {
        $draft = MailDraft::with('mail')->find($draftId);
        if (! $draft || ! $draft->mail) {
            return 'Proposition introuvable.';
        }
        $mail = $draft->mail;

        if (in_array($action, ['send', 'fix'], true) && ! $draft->isSendable()) {
            return 'Cette proposition n\'est plus d\'actualité ('.$mail->status.'). /mail '.$mail->id.' pour revoir la dernière.';
        }

        switch ($action) {
            case 'send':
                if ($block = Attachments::blockReason($mail, $draft)) {
                    $this->telegram->send('<b>'.Telegram::e($block).'</b>'."\nRien n'a été envoyé.");
                    $this->present($mail);

                    return null;
                }
                try {
                    $this->sender->send($draft);
                } catch (Throwable $e) {
                    report($e);
                    $this->telegram->send('Échec de l\'envoi : '.Telegram::e(str($e->getMessage())->limit(300))."\nLa proposition reste disponible.");
                    $this->present($mail);

                    return null;
                }

                $files = $mail->attachments();

                return 'Envoyé à '.Telegram::e($draft->to_email).' depuis '.Telegram::e($mail->boxAddress())
                    .($files->isEmpty() ? ', sans pièce jointe.' : ', avec 📎 '.Telegram::e($files->map(fn ($f) => $f->label())->implode(', ')).'.');

            case 'fix':
                Awaiting::set('mail_fix', ['draft' => $draft->id], 60);

                return 'Que faut-il changer dans le mail à '.Telegram::e($mail->sender())." ?\n(Dicte ta correction, par exemple « plus court, propose mardi 14 h ».)";

            case 'self':
            case 'done':
                $this->close($mail, 'repondu_main');

                return 'Noté : réponse faite par toi.';

            case 'skip':
                $this->close($mail, 'ignore');

                return $mail->direction === 'sortant' ? 'Mail annulé, rien n\'a été envoyé.' : 'Mail classé sans réponse.';
        }

        return null;
    }

    /** Bouton « Rédiger une réponse » sous un mail présenté sans proposition. */
    public function requestDraft(int $mailId): string
    {
        $mail = MailMessage::find($mailId);
        if (! $mail || ! in_array($mail->status, ['analyse', 'vu', 'silencieux'], true)) {
            return 'Ce mail a déjà une réponse en cours ou a été traité. /mail '.$mailId.' pour le revoir.';
        }
        DraftMail::dispatch($mail);

        return 'Je rédige une réponse, elle arrive dans un instant.';
    }

    public function markSeen(int $mailId): string
    {
        MailMessage::whereKey($mailId)->where('status', 'analyse')->update(['status' => 'vu']);

        return 'Noté.';
    }

    /** Correction dictée : la nouvelle version est rédigée en tâche de fond puis présentée. */
    public function requestRedraft(int $draftId, string $instruction): string
    {
        $draft = MailDraft::with('mail')->find($draftId);
        if (! $draft || ! $draft->isSendable()) {
            return 'Cette proposition n\'est plus d\'actualité.';
        }

        $note = '';
        $box = self::boxFromInstruction($instruction);
        if ($box && $box !== $draft->mail->box) {
            $draft->mail->update(['box' => $box]);
            $note = 'Boîte d\'envoi changée : '.Telegram::e((string) config("mailboxes.boxes.{$box}.address")).".\n";
        }
        RedraftMail::dispatch($draft, $instruction);

        return $note.'Je réécris le mail, il arrive dans un instant.';
    }

    /** « envoie depuis guillaume lucan immo », « prends la boîte perso »… → clé de boîte, ou null. */
    public static function boxFromInstruction(string $text): ?string
    {
        $t = mb_strtolower($text);
        if (! preg_match('/bo[iî]te|depuis|adresse|envoie|envoyer|compte|mail/u', $t)) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/guichbret|bo[iî]te perso|adresse perso|perso\b/u', $t) => 'guichbret',
            (bool) preg_match('/guillaume[ ._-]*lucan|lucan[ ._-]*immo|\bimmo\b/u', $t) => 'guillaume_lucan_immo',
            (bool) preg_match('/horizon/u', $t) => 'lucan_horizon',
            default => null,
        };
    }

    private function close(MailMessage $mail, string $status): void
    {
        $mail->update(['status' => $status]);
        MailDraft::where('mail_message_id', $mail->id)->where('status', 'proposed')->update(['status' => 'cancelled']);
    }
}
