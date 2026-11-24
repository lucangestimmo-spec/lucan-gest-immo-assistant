<?php

namespace App\Mailbox;

use App\Jobs\AnalyzeMail;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Models\Setting;
use App\Services\Telegram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lit la boîte de réception des boîtes configurées (lecture seule), enregistre
 * les nouveaux mails une seule fois (Message-ID), et lance leur analyse.
 * Vérifie aussi si Guillaume a déjà répondu lui-même depuis Gmail.
 */
class MailFetcher
{
    public function __construct(private Telegram $telegram) {}

    /** @return array<string, int|string> statistiques par boîte */
    public function run(?int $backfillDays = null): array
    {
        $startedAt = $this->startedAt($backfillDays);
        $stats = [];

        foreach (array_keys((array) config('mailboxes.boxes')) as $key) {
            try {
                $stats[$key] = $this->fetchBox($key, $startedAt);
            } catch (Throwable $e) {
                $stats[$key] = 'erreur : '.$e->getMessage();
                Log::warning("Agent Réponses : lecture de {$key} impossible", ['error' => $e->getMessage()]);
                $this->alertOnce($key, $e->getMessage());
            }
        }

        foreach (array_keys((array) config('mailboxes.boxes')) as $key) {
            try {
                $this->detectManualReplies($key);
            } catch (Throwable $e) {
                Log::warning("Agent Réponses : contrôle des réponses manuelles impossible sur {$key}", ['error' => $e->getMessage()]);
            }
        }

        return $stats;
    }

    private function fetchBox(string $key, Carbon $startedAt): int
    {
        $mailbox = ReaderMailbox::forBox($key);
        $mailbox->connect();
        $new = 0;

        try {
            $mailbox->examine('INBOX');
            $since = now()->subDays((int) config('mailboxes.lookback_days'));
            $uids = $mailbox->searchSince($since->lt($startedAt) ? $startedAt : $since);
            $myAddresses = $this->myAddresses();
            $skipLabels = (array) config('mailboxes.skip_labels');
            $wait = now()->subMinutes((int) config('mailboxes.wait_for_sorting_minutes'));

            foreach ($mailbox->fetchMeta($uids) as $meta) {
                $headers = MimeParser::parse($meta['headers']."\r\n\r\n");
                $messageId = $headers->messageId();
                $receivedAt = $this->internalDate($meta['internaldate']) ?? now();

                if (! $messageId || $receivedAt->lt($startedAt)) {
                    continue;
                }
                if (array_intersect($meta['labels'], $skipLabels)) {
                    continue;
                }
                if (in_array($headers->from()['email'] ?? '', $myAddresses, true)) {
                    continue; // mes propres mails, résumé quotidien de l'agent du Mac…
                }

                $existing = MailMessage::where('message_id', $messageId)->first();
                if ($existing) {
                    $seen = array_values(array_unique(array_merge($existing->seen_in ?? [], [$key])));
                    $updates = ['seen_in' => $seen];
                    if ($existing->box === $key && ! $existing->gm_thread_id) {
                        $updates['gm_thread_id'] = $meta['thrid'];
                    }
                    $existing->update($updates);

                    continue;
                }

                $sorted = (bool) array_filter($meta['labels'], fn ($l) => str_starts_with($l, 'Agent/'));
                if (! $sorted && $receivedAt->gt($wait)) {
                    continue; // on laisse l'agent du Mac le trier d'abord
                }

                $mail = MimeParser::parse($mailbox->fetchRaw($meta['uid']));
                $replyBox = $this->replyBox($mail, $key);
                $from = $mail->from();

                $record = MailMessage::create([
                    'message_id' => $messageId,
                    'box' => $replyBox,
                    'seen_in' => [$key],
                    'uid' => $meta['uid'],
                    'gm_thread_id' => $replyBox === $key ? $meta['thrid'] : null,
                    'from_email' => $from['email'] ?? null,
                    'from_name' => $from['name'] ?? null,
                    'reply_to' => $mail->addresses('reply-to')[0]['email'] ?? null,
                    'to' => $mail->addresses('to'),
                    'cc' => $mail->addresses('cc'),
                    'subject' => mb_substr((string) $mail->header('subject'), 0, 1000),
                    'received_at' => $receivedAt,
                    'body_text' => mb_substr($mail->text.($mail->attachments ? "\n\n[Pièces jointes : ".implode(', ', $mail->attachments).']' : ''), 0, 60000),
                    'references' => implode(' ', $mail->references()),
                    'labels' => $meta['labels'],
                    'status' => 'nouveau',
                ]);

                AnalyzeMail::dispatch($record);
                $new++;
            }
        } finally {
            $mailbox->logout();
        }

        return $new;
    }

    /** Si Guillaume a répondu depuis Gmail, on retire la proposition en attente. */
    private function detectManualReplies(string $key): void
    {
        $pending = MailMessage::where('box', $key)->where('status', 'propose')->whereNotNull('gm_thread_id')->get();
        if ($pending->isEmpty()) {
            return;
        }

        $mailbox = ReaderMailbox::forBox($key);
        $mailbox->connect();

        try {
            $all = $mailbox->specialFolder('\\All');
            if (! $all) {
                return;
            }
            $mailbox->examine($all);
            $address = strtolower((string) config("mailboxes.boxes.{$key}.address"));

            foreach ($pending as $mail) {
                foreach ($mailbox->fetchMeta($mailbox->searchThread($mail->gm_thread_id)) as $meta) {
                    $headers = MimeParser::parse($meta['headers']."\r\n\r\n");
                    $date = $this->internalDate($meta['internaldate']);
                    if (($headers->from()['email'] ?? '') === $address && $date && $mail->received_at && $date->gt($mail->received_at)) {
                        $mail->update(['status' => 'repondu_main']);
                        MailDraft::where('mail_message_id', $mail->id)->where('status', 'proposed')->update(['status' => 'cancelled']);
                        $this->telegram->send('Tu as déjà répondu depuis Gmail à '.Telegram::e($mail->sender()).' (« '.Telegram::e($mail->subject).' ») : proposition retirée.');
                        break;
                    }
                }
            }
        } finally {
            $mailbox->logout();
        }
    }

    /** Boîte d'envoi : la première boîte configurée à laquelle le mail était adressé. */
    private function replyBox(MimeParser $mail, string $foundIn): string
    {
        $recipients = array_column(array_merge($mail->addresses('to'), $mail->addresses('cc'), $mail->addresses('delivered-to')), 'email');
        foreach ((array) config('mailboxes.boxes') as $key => $box) {
            if (in_array(strtolower($box['address']), $recipients, true)) {
                return $key;
            }
        }

        return $foundIn;
    }

    /** @return list<string> */
    private function myAddresses(): array
    {
        return array_map(fn ($b) => strtolower($b['address']), array_values((array) config('mailboxes.boxes')));
    }

    /** Au premier passage, on part de maintenant : pas d'avalanche d'anciens mails. */
    private function startedAt(?int $backfillDays): Carbon
    {
        if ($backfillDays !== null) {
            return now()->subDays($backfillDays);
        }

        $value = Setting::get('mail.started_at');
        if (! $value) {
            Setting::put('mail.started_at', now()->toIso8601String());

            return now();
        }

        return Carbon::parse($value);
    }

    private function internalDate(string $value): ?Carbon
    {
        try {
            return Carbon::createFromFormat('d-M-Y H:i:s O', trim($value))->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /** Une alerte Telegram par boîte et par jour au plus. */
    private function alertOnce(string $key, string $error): void
    {
        $flag = "mail.alert.{$key}";
        if (Setting::get($flag) === now()->toDateString()) {
            return;
        }
        Setting::put($flag, now()->toDateString());
        $this->telegram->send("Agent Réponses : impossible de lire la boîte {$key}.\n".Telegram::e(str($error)->limit(200)));
    }
}
