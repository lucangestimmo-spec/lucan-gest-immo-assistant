<?php

namespace App\Mailbox;

use App\Agents\MailAgent;
use App\Jobs\ContinueCompose;
use App\Models\InboxMessage;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Models\TelegramFile;
use App\Services\Awaiting;
use App\Services\Telegram;
use App\Telegram\FileStore;
use Illuminate\Support\Str;

/**
 * Préparation d'un nouveau mail demandé sur Telegram, étape par étape :
 *
 *   1. destinataire : un seul contact → retenu et affiché avec son adresse complète ;
 *                     plusieurs → un bouton par contact ; aucun → l'adresse est demandée.
 *                     Aucune adresse n'est jamais devinée.
 *   2. pièces jointes : fichier du message, du message auquel Guillaume répond,
 *                     ou fichier reçu juste avant ; plusieurs candidats → boutons.
 *   3. garde-fou : la demande parle d'un fichier et aucun n'est joint → « ⚠️ Pièce jointe manquante ».
 *   4. rédaction puis aperçu (De, À, Objet, Corps, 📎) : rien ne part sans le ✅.
 *
 * Statuts du mail pendant la préparation : preparation, attente_pj, puis propose.
 * Chaque message à Guillaume est envoyé ici ; la valeur renvoyée résume l'état pour le Chef.
 */
class ComposeFlow
{
    public function __construct(
        private ContactFinder $contacts,
        private MailAgent $agent,
        private MailActions $actions,
        private Telegram $telegram,
        private FileStore $files,
    ) {}

    /** Appelé par l'outil compose_mail du Chef. */
    public function start(InboxMessage $request, array $input): string
    {
        $boxes = (array) config('mailboxes.boxes');
        $explicitBox = isset($input['boite']) && isset($boxes[$input['boite']]) ? (string) $input['boite'] : null;
        $requestText = trim((string) $request->content);

        $mail = MailMessage::create([
            'message_id' => 'sortant-'.Str::uuid().'@assistant.lucan',
            'direction' => 'sortant',
            'box' => $explicitBox ?? (string) array_key_first($boxes),
            'seen_in' => [],
            'from_email' => null,   // pour un mail sortant : le destinataire, fixé à l'étape 1
            'subject' => ($input['objet'] ?? '') !== '' ? $input['objet'] : null,
            'received_at' => now(),
            'body_text' => (string) $input['consigne'],
            'category' => 'nouveau_mail',
            'needs_reply' => true,
            'reply_channel' => 'email',
            'status' => 'preparation',
            'attachment_ids' => [],
            'compose' => [
                'request_id' => $request->id,
                'destinataire' => (string) $input['destinataire'],
                'contexte' => (string) ($input['contexte'] ?? ''),
                'box_explicit' => $explicitBox !== null,
                // Seuls les mots de Guillaume comptent ici, pas la consigne reformulée par le modèle.
                'mentions_attachment' => Attachments::requestMentions($requestText),
                'files_resolved' => false,
            ],
        ]);

        // Fichiers désignés explicitement par le Chef (« F12 »).
        $named = $this->namedFiles((array) ($input['pieces_jointes'] ?? []));
        if ($named !== []) {
            Attachments::attach($mail, $named);
            $this->setCompose($mail, ['files_resolved' => true]);
        }

        return $this->advance($mail);
    }

    /** Fait avancer la préparation jusqu'à la prochaine question ou jusqu'à l'aperçu. */
    public function advance(MailMessage $mail): string
    {
        $mail->refresh();
        $c = (array) $mail->compose;
        $who = $c['destinataire'] ?? 'ce contact';

        // 1. Destinataire.
        if (! $mail->from_email) {
            $found = $this->contacts->find((string) $who, (string) ($c['contexte'] ?? ''));

            if ($found === []) {
                Awaiting::set('mail_address', ['mail' => $mail->id], 30);
                $this->telegram->send('Je ne trouve aucun contact pour « '.Telegram::e($who).' » dans les 3 boîtes'
                    .(app(GoogleContacts::class)->enabled() ? ' ni dans les contacts Google' : '')
                    .".\nQuelle est son adresse mail ? (Je n'en devine aucune.)");

                return "Aucun contact trouvé pour « {$who} ». L'adresse a déjà été demandée à Guillaume : sa prochaine réponse sera lue comme l'adresse. N'invente aucune adresse.";
            }

            if (count($found) > 1) {
                $this->setCompose($mail, ['contacts' => $found]);
                $buttons = [];
                foreach ($found as $i => $contact) {
                    $buttons[] = [['text' => mb_strimwidth(self::contactLabel($contact), 0, 60, '…'), 'callback_data' => "ct:{$mail->id}:{$i}"]];
                }
                $buttons[] = [['text' => 'Autre adresse', 'callback_data' => "ct:{$mail->id}:x"]];
                $this->telegram->send('Plusieurs contacts pour « '.Telegram::e($who).' ». Lequel ?', $buttons);

                return "Plusieurs contacts possibles pour « {$who} » : un bouton par contact a été envoyé à Guillaume. Attends son choix, n'en choisis aucun toi-même.";
            }

            $this->setRecipient($mail, $found[0]);
            $mail->refresh();
            $c = (array) $mail->compose;
        }

        // 2. Pièces jointes.
        if (empty($c['files_resolved'])) {
            $request = InboxMessage::find($c['request_id'] ?? 0);
            $candidates = $request ? Attachments::candidates($request) : collect();

            if ($candidates->count() > 1) {
                $this->setCompose($mail, ['files' => $candidates->pluck('id')->all()]);
                $buttons = $candidates->map(fn (TelegramFile $f) => [['text' => '📎 '.mb_strimwidth($f->label(), 0, 55, '…'), 'callback_data' => "pj:{$mail->id}:{$f->id}"]])->all();
                $buttons[] = [['text' => 'Tous les fichiers', 'callback_data' => "pj:{$mail->id}:all"]];
                $this->telegram->send('Plusieurs fichiers reçus récemment. Lequel joindre au mail pour '.Telegram::e($mail->sender()).' ?', $buttons);

                return 'Plusieurs fichiers candidats : la question a été posée à Guillaume avec un bouton par fichier. Attends son choix.';
            }

            if ($candidates->count() === 1) {
                Attachments::attach($mail, $candidates);
            }
            $this->setCompose($mail, ['files_resolved' => true]);
            $mail->refresh();
        }

        foreach ($mail->attachments() as $file) {
            $this->files->ensureDownloaded($file);
        }

        // 3. Garde-fou : la demande parle d'un fichier, aucun n'est joint.
        if (! empty($mail->compose['mentions_attachment']) && $mail->attachments()->isEmpty()) {
            $mail->update(['status' => 'attente_pj']);
            $this->telegram->send('<b>'.Attachments::MISSING.'</b>'."\n"
                .'Ta demande parle d\'un fichier pour '.Telegram::e($mail->sender()).", mais je n'en ai reçu aucun. Rien n'est envoyé.\n"
                .'Envoie le fichier ici : je te proposerai de le joindre à ce mail.');

            return Attachments::MISSING.' : la demande parle d\'un fichier mais aucun n\'a été reçu. Guillaume a été prévenu, rien n\'est préparé ni envoyé. Ne dis pas qu\'un fichier est joint.';
        }

        // 4. Rédaction et aperçu.
        $mail->update(['status' => 'analyse']);
        $draft = $this->agent->draft($mail);
        $this->actions->present($mail);

        return $this->summary($mail->refresh(), $draft);
    }

    /** Bouton « ct:{mail}:{index|x} ». */
    public function chooseContact(int $mailId, string $choice): string
    {
        $mail = MailMessage::find($mailId);
        if (! $mail || $mail->status !== 'preparation' || $mail->from_email) {
            return 'Ce choix n\'est plus d\'actualité.';
        }

        if ($choice === 'x') {
            Awaiting::set('mail_address', ['mail' => $mail->id], 30);

            return 'Quelle est son adresse mail ?';
        }

        $contact = ((array) ($mail->compose['contacts'] ?? []))[(int) $choice] ?? null;
        if (! $contact) {
            return 'Contact introuvable.';
        }
        $this->setRecipient($mail, $contact);
        ContinueCompose::dispatch($mail);

        return 'Destinataire : '.Telegram::e(self::contactLabel($contact)).'. Je prépare l\'aperçu.';
    }

    /** Bouton « pj:{mail}:{fichier|all} » : choix parmi les candidats, ou fichier reçu pour un mail bloqué. */
    public function chooseFile(int $mailId, string $choice): string
    {
        $mail = MailMessage::find($mailId);
        if (! $mail || ! in_array($mail->status, ['preparation', 'attente_pj', 'propose'], true)) {
            return 'Ce mail n\'est plus en préparation.';
        }

        $ids = $choice === 'all' ? (array) ($mail->compose['files'] ?? []) : [(int) $choice];
        $files = TelegramFile::whereIn('id', $ids)->where('status', '!=', 'erreur')
            ->where(fn ($q) => $q->whereNull('mail_message_id')->orWhere('mail_message_id', $mail->id))
            ->get();
        if ($files->isEmpty()) {
            return 'Fichier introuvable ou déjà joint à un autre mail.';
        }

        Attachments::attach($mail, $files);
        $this->setCompose($mail, ['files_resolved' => true]);
        $joined = $files->map(fn ($f) => Telegram::e($f->label()))->implode(', ');

        if ($mail->status === 'propose') {
            // Mail déjà rédigé : nouvel aperçu avec la pièce jointe.
            foreach ($files as $file) {
                $this->files->ensureDownloaded($file);
            }
            $this->actions->present($mail);

            return "📎 Joint : {$joined}.";
        }

        if ($mail->status === 'attente_pj') {
            $mail->update(['status' => 'preparation']);
        }
        ContinueCompose::dispatch($mail);

        return "📎 Joint : {$joined}. Je prépare l'aperçu.";
    }

    /**
     * Réponse à « Quelle est son adresse mail ? ». Renvoie null si le texte ne contient aucune adresse
     * (le message part alors au Chef), '' si la suite a été envoyée, ou une question.
     */
    public function provideAddress(int $mailId, string $text): ?string
    {
        $mail = MailMessage::find($mailId);
        if (! $mail || $mail->status !== 'preparation') {
            return null;
        }

        $mine = array_map(fn ($b) => strtolower((string) $b['address']), array_values((array) config('mailboxes.boxes')));
        $emails = array_values(array_diff(ContactFinder::extractEmails($text), $mine));
        if ($emails === []) {
            return null;
        }
        if (count($emails) > 1) {
            Awaiting::set('mail_address', ['mail' => $mail->id], 30);

            return 'J\'ai lu plusieurs adresses ('.Telegram::e(implode(', ', $emails)).'). À laquelle écrire ?';
        }

        $box = MailActions::boxFromInstruction($text);
        if ($box) {
            $mail->update(['box' => $box]);
            $this->setCompose($mail, ['box_explicit' => true]);
        }
        $this->setRecipient($mail, $this->contacts->find($emails[0])[0]);
        $this->advance($mail);

        return '';
    }

    /**
     * Boutons « Joindre au mail pour X » proposés quand un fichier arrive alors qu'un mail récent
     * est bloqué faute de pièce jointe.
     *
     * @return list<list<array{text: string, callback_data: string}>>
     */
    public function buttonsForWaitingMails(TelegramFile $file): array
    {
        $since = now()->subMinutes((int) config('assistant.attachment_window_minutes', 60));
        $buttons = [];

        $mails = MailMessage::whereIn('status', ['attente_pj', 'propose'])->where('updated_at', '>=', $since)
            ->latest('updated_at')->limit(10)->get();
        foreach ($mails as $mail) {
            if ($mail->status === 'propose') {
                $draft = $mail->drafts()->where('status', 'proposed')->orderByDesc('version')->first();
                if (! $draft || ! Attachments::blockReason($mail, $draft)) {
                    continue;
                }
            }
            $to = $mail->direction === 'sortant' ? $mail->sender() : (string) ($mail->reply_to ?: $mail->from_email);
            $buttons[] = [['text' => mb_strimwidth("📎 Joindre au mail pour {$to}", 0, 60, '…'), 'callback_data' => "pj:{$mail->id}:{$file->id}"]];
            if (count($buttons) === 3) {
                break;
            }
        }

        return $buttons;
    }

    private function summary(MailMessage $mail, MailDraft $draft): string
    {
        $files = $mail->attachments();
        $block = Attachments::blockReason($mail, $draft);

        return "Aperçu du mail #{$mail->id} affiché à Guillaume : à {$mail->sender()}, depuis {$mail->boxAddress()}. "
            .'Pièces jointes : '.($files->isEmpty() ? 'aucune' : $files->map(fn ($f) => $f->label())->implode(', ')).'. '
            .($block ? "ENVOI BLOQUÉ : {$block} " : 'Rien ne part sans son ✅. ')
            .'Confirme en une ligne sans recopier le mail, et ne cite comme pièces jointes que celles listées ici.';
    }

    /** @param array{email: string, name?: string, box?: string} $contact */
    private function setRecipient(MailMessage $mail, array $contact): void
    {
        $update = ['from_email' => strtolower($contact['email']), 'from_name' => ($contact['name'] ?? '') !== '' ? $contact['name'] : null];
        if (empty($mail->compose['box_explicit']) && ! empty($contact['box']) && config("mailboxes.boxes.{$contact['box']}")) {
            $update['box'] = $contact['box'];
        }
        $mail->update($update);
    }

    private function setCompose(MailMessage $mail, array $values): void
    {
        $mail->refresh();
        $mail->update(['compose' => array_merge((array) $mail->compose, $values)]);
    }

    /** @return list<TelegramFile> */
    private function namedFiles(array $refs): array
    {
        $ids = array_filter(array_map(fn ($r) => (int) preg_replace('/\D/', '', (string) $r), $refs));

        return $ids ? TelegramFile::whereIn('id', $ids)->where('status', '!=', 'erreur')->whereNull('mail_message_id')->get()->all() : [];
    }

    public static function contactLabel(array $contact): string
    {
        return ($contact['name'] ?? '') !== '' ? "{$contact['name']} <{$contact['email']}>" : $contact['email'];
    }
}
