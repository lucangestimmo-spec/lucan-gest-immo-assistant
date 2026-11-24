<?php

namespace App\Mailbox;

use App\Models\InboxMessage;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Models\TelegramFile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Pièces jointes des mails : quels fichiers Telegram rattacher à une demande,
 * et garde-fou bloquant « ⚠️ Pièce jointe manquante ».
 */
class Attachments
{
    public const MISSING = '⚠️ Pièce jointe manquante';

    /** Limite Gmail : 25 Mo par mail, encodage compris. */
    public const MAX_TOTAL_BYTES = 18 * 1024 * 1024;

    /** La demande de Guillaume parle-t-elle d'un fichier à joindre ? (« envoie ça à… », « ce document », « la pj »…) */
    public static function requestMentions(?string $text): bool
    {
        $t = self::fold((string) $text);
        if ($t === '') {
            return false;
        }

        $patterns = [
            // « ce document », « le fichier », « la photo », « ces pdf »…
            '/\b(ce|cet|cette|ces|le|la|les|mon|ma|mes)\s+(documents?|docs?|fichiers?|pdf|photos?|images?|scans?|plans?|captures?|pieces?\s+jointes?|pj)\b/',
            // « la pj », « en p.j. »
            '/\bp\.?\s?j\b/',
            '/\bpieces?\s+jointes?\b/',
            '/\bci[\s-]?joint/',
            // « joins le devis », « à joindre »
            '/\b(joins|joint|joindre)\b/',
            // « envoie ça à Eva », « transmets-lui cela », « fais suivre ceci »
            '/\b(envoi\w*|transmet\w*|transfer\w*|renvoi\w*|fais\s+suivre|faire\s+suivre|forward\w*)([\s-]+(lui|leur|moi))?[\s-]+(ca|cela|ceci)\b/',
            // « envoie-le à Eva » (pronom accroché au verbe)
            '/\b(envoie|transmets|transfere|renvoie)-(le|la|les)\b/',
        ];

        foreach ($patterns as $p) {
            if (preg_match($p, $t)) {
                return true;
            }
        }

        return false;
    }

    /** Le corps du mail annonce-t-il une pièce jointe ? */
    public static function bodyMentions(?string $body): bool
    {
        $t = self::fold((string) $body);

        return (bool) preg_match('/\bci[\s-]?joint|\bpieces?\s+jointes?\b|\ben\s+p\.?\s?j\b|\bvous\s+trouverez\s+(ci[\s-]?)?(joint|attache)|\bje\s+(vous\s+|te\s+)?joins\b|\ben\s+annexe\b/', $t);
    }

    /**
     * Fichiers candidats pour une demande, par ordre de priorité :
     * 1. le fichier porté par le message lui-même (légende « envoie ça à X ») ;
     * 2. le fichier du message auquel Guillaume répond sur Telegram ;
     * 3. les fichiers reçus récemment et pas encore joints à un mail.
     *
     * @return Collection<int, TelegramFile>
     */
    public static function candidates(InboxMessage $request): Collection
    {
        $own = TelegramFile::where('inbox_message_id', $request->id)->where('status', '!=', 'erreur')->orderBy('id')->get();
        if ($own->isNotEmpty()) {
            return $own;
        }

        $replyTo = $request->raw['reply_to_message']['message_id'] ?? null;
        if ($replyTo) {
            $replied = TelegramFile::where(fn ($q) => $q->where('telegram_message_id', $replyTo)->orWhere('notice_message_id', $replyTo))
                ->where('status', '!=', 'erreur')->orderBy('id')->get();
            if ($replied->isNotEmpty()) {
                return $replied;
            }
        }

        $since = ($request->created_at ?? now())->copy()->subMinutes((int) config('assistant.attachment_window_minutes', 60));

        return TelegramFile::whereNull('mail_message_id')
            ->where('status', '!=', 'erreur')
            ->where('created_at', '>=', $since)
            ->orderBy('id')
            ->get();
    }

    /** Rattache des fichiers à un mail (ils ne seront plus proposés pour un autre). */
    public static function attach(MailMessage $mail, iterable $files): void
    {
        $ids = array_map('intval', (array) ($mail->attachment_ids ?? []));
        foreach ($files as $file) {
            $ids[] = (int) $file->id;
            $file->update(['mail_message_id' => $mail->id]);
        }
        $mail->update(['attachment_ids' => array_values(array_unique($ids))]);
    }

    /**
     * Raison pour laquelle ce mail ne peut pas partir, ou null s'il peut partir.
     * Appelé à l'aperçu ET par MailSender juste avant l'envoi.
     */
    public static function blockReason(MailMessage $mail, ?MailDraft $draft): ?string
    {
        $files = $mail->attachments();

        if ($files->isEmpty()) {
            if (! empty($mail->compose['mentions_attachment'])) {
                return self::MISSING.' : ta demande parle d\'un fichier, mais aucun n\'est joint.';
            }
            if ($draft && (self::bodyMentions($draft->body) || self::bodyMentions($draft->subject))) {
                return self::MISSING.' : le mail annonce une pièce jointe, mais aucune n\'est jointe.';
            }

            return null;
        }

        foreach ($files as $file) {
            if (! $file->isDownloaded()) {
                return self::MISSING.' : « '.$file->file_name.' » n\'a pas pu être récupéré depuis Telegram.';
            }
        }

        if ($files->sum('size') > self::MAX_TOTAL_BYTES) {
            return 'Pièces jointes trop lourdes pour Gmail ('.TelegramFile::humanSize((int) $files->sum('size')).').';
        }

        return null;
    }

    public static function fold(string $text): string
    {
        return mb_strtolower(Str::ascii(str_replace(['’', '‘'], "'", $text)));
    }
}
