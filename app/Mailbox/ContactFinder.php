<?php

namespace App\Mailbox;

use App\Models\MailMessage;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Retrouve l'adresse d'un contact à partir d'un nom (« Quentin Doremus »)
 * dans les mails déjà échangés sur les boîtes configurées (lecture seule).
 */
class ContactFinder
{
    /**
     * @return list<array{email: string, name: string, box: string, count: int, last: ?string}>
     */
    public function find(string $query): array
    {
        $query = trim($query);
        if (filter_var($query, FILTER_VALIDATE_EMAIL)) {
            return [['email' => strtolower($query), 'name' => '', 'box' => $this->lastBoxFor(strtolower($query)), 'count' => 1, 'last' => null]];
        }

        $tokens = array_values(array_filter(preg_split('/\s+/', self::ascii($query)), fn ($t) => strlen($t) >= 2));
        if ($tokens === []) {
            return [];
        }
        usort($tokens, fn ($a, $b) => strlen($b) <=> strlen($a));
        $term = preg_replace("/[^A-Za-z0-9@._'-]/", '', $tokens[0]);
        $mine = array_map(fn ($b) => strtolower($b['address']), array_values((array) config('mailboxes.boxes')));

        /** @var array<string, array{email: string, name: string, box: string, count: int, last: ?Carbon}> $found */
        $found = [];
        $add = function (string $email, string $name, string $box, ?Carbon $date) use (&$found, $tokens, $mine) {
            $email = strtolower($email);
            if ($email === '' || in_array($email, $mine, true)) {
                return;
            }
            $haystack = self::ascii($name.' '.$email);
            foreach ($tokens as $t) {
                if (! str_contains($haystack, $t)) {
                    return;
                }
            }
            $entry = $found[$email] ?? ['email' => $email, 'name' => $name, 'box' => $box, 'count' => 0, 'last' => null];
            $entry['count']++;
            if ($name !== '' && $entry['name'] === '') {
                $entry['name'] = $name;
            }
            if ($date && (! $entry['last'] || $date->gt($entry['last']))) {
                $entry['last'] = $date;
                $entry['box'] = $box;
            }
            $found[$email] = $entry;
        };

        // 1. Mails déjà connus de l'assistant.
        foreach (MailMessage::where('direction', 'entrant')->latest('received_at')->limit(500)->get() as $m) {
            $add((string) $m->from_email, (string) $m->from_name, $m->box, $m->received_at);
        }

        // 2. Historique Gmail des boîtes (« Tous les messages »), en lecture seule.
        if (strlen($term) >= 2) {
            foreach ((array) config('mailboxes.boxes') as $key => $box) {
                try {
                    $mailbox = ReaderMailbox::forBox($key);
                    $mailbox->connect();
                    try {
                        $all = $mailbox->specialFolder('\\All');
                        if (! $all) {
                            continue;
                        }
                        $mailbox->examine($all);
                        $uids = array_slice($mailbox->searchContact($term), -30);
                        foreach ($mailbox->fetchMeta($uids) as $meta) {
                            $headers = MimeParser::parse($meta['headers']."\r\n\r\n");
                            $date = self::date($meta['internaldate']);
                            foreach (['from', 'to', 'cc'] as $h) {
                                foreach ($headers->addresses($h) as $a) {
                                    $add($a['email'], $a['name'], $key, $date);
                                }
                            }
                        }
                    } finally {
                        $mailbox->logout();
                    }
                } catch (Throwable) {
                    // Une boîte injoignable ne bloque pas la recherche dans les autres.
                }
            }
        }

        $list = array_values($found);
        usort($list, fn ($a, $b) => [$b['count'], $b['last']?->timestamp ?? 0] <=> [$a['count'], $a['last']?->timestamp ?? 0]);

        return array_map(fn ($c) => [...$c, 'last' => $c['last']?->format('d/m/Y')], array_slice($list, 0, 5));
    }

    private function lastBoxFor(string $email): string
    {
        return MailMessage::where('from_email', $email)->latest('received_at')->value('box')
            ?? (string) array_key_first((array) config('mailboxes.boxes'));
    }

    public static function ascii(string $text): string
    {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        return strtolower(is_string($converted) ? $converted : $text);
    }

    private static function date(string $value): ?Carbon
    {
        try {
            return Carbon::createFromFormat('d-M-Y H:i:s O', trim($value));
        } catch (Throwable) {
            return null;
        }
    }
}
