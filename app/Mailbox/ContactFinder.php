<?php

namespace App\Mailbox;

use App\Models\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Retrouve l'adresse d'un contact à partir d'un nom (« Quentin Doremus », « Eva »).
 *
 * Sources, toutes en lecture seule :
 * 1. les mails déjà connus de l'assistant (From, To, Cc) ;
 * 2. l'historique Gmail des 3 boîtes (From, To, Cc) ;
 * 3. les contacts Google, si le branchement est activé.
 *
 * Comparaison sans majuscules ni accents, mot par mot (« eva » trouve « Eva MEZATNI »,
 * pas « Geneva »). Ne devine jamais : l'appelant affiche un résultat unique,
 * propose un bouton par contact s'il y en a plusieurs, demande l'adresse s'il n'y en a aucun.
 */
class ContactFinder
{
    public const MAX_RESULTS = 6;

    /** Mots qui décrivent la personne sans faire partie de son nom ni de son adresse. */
    private const STOPWORDS = [
        'a', 'au', 'aux', 'de', 'du', 'des', 'd', 'l', 'la', 'le', 'les', 'et', 'ou', 'chez', 'pour', 'avec',
        'mon', 'ma', 'mes', 'ton', 'ta', 'son', 'sa', 'ses', 'notre', 'votre', 'leur',
        'agence', 'cabinet', 'societe', 'ste', 'entreprise', 'groupe', 'bureau', 'etude', 'service',
        'm', 'mr', 'mme', 'mlle', 'me', 'madame', 'monsieur', 'mademoiselle', 'maitre', 'dr', 'docteur',
    ];

    public function __construct(private GoogleContacts $google) {}

    /**
     * @param  string  $query  nom ou adresse du destinataire
     * @param  string  $context  précisions qui servent seulement à ordonner (« agence d'Orange »)
     * @return list<array{email: string, name: string, box: string, count: int, last: ?string}>
     */
    public function find(string $query, string $context = ''): array
    {
        $query = trim($query);

        $mine = array_map(fn ($b) => strtolower((string) $b['address']), array_values((array) config('mailboxes.boxes')));

        // Une adresse donnée telle quelle n'est pas devinée : on la prend (hors adresses de Guillaume).
        $emails = array_values(array_diff(self::extractEmails($query), $mine));
        if ($emails !== []) {
            return array_map(function ($email) {
                $known = MailMessage::where('from_email', $email)->whereNotNull('from_name')->latest('received_at')->first();

                return ['email' => $email, 'name' => (string) ($known?->from_name ?? ''), 'box' => $this->lastBoxFor($email), 'count' => 1, 'last' => null];
            }, array_slice($emails, 0, self::MAX_RESULTS));
        }

        $tokens = self::tokens($query);
        if ($tokens === []) {
            return [];
        }
        $contextTokens = array_values(array_diff(self::tokens($context), $tokens));

        /** @var array<string, array{email: string, name: string, box: string, count: int, last: ?Carbon, name_hits: int, domain_hits: int, context: int}> $found */
        $found = [];
        $add = function (string $email, string $name, string $box, ?Carbon $date) use (&$found, $tokens, $contextTokens, $mine) {
            $email = strtolower(trim($email));
            if ($email === '' || ! str_contains($email, '@') || in_array($email, $mine, true) || self::isRobot($email)) {
                return;
            }
            [$local, $domain] = explode('@', $email, 2) + [1 => ''];
            $nameWords = array_merge(self::words($name), self::words($local), [self::fold($local)]);
            $domainWords = self::words($domain);

            $nameHits = 0;
            $domainHits = 0;
            foreach ($tokens as $t) {
                if (self::prefixOfAny($t, $nameWords)) {
                    $nameHits++;
                } elseif (self::prefixOfAny($t, $domainWords)) {
                    $domainHits++;
                }
            }
            if ($nameHits === 0 && $domainHits === 0) {
                return;
            }
            $contextHits = 0;
            foreach ($contextTokens as $t) {
                if (self::prefixOfAny($t, array_merge($nameWords, $domainWords))) {
                    $contextHits++;
                }
            }

            $entry = $found[$email] ?? ['email' => $email, 'name' => '', 'box' => $box, 'count' => 0, 'last' => null,
                'name_hits' => $nameHits, 'domain_hits' => $domainHits, 'context' => $contextHits];
            $entry['count']++;
            if ($name !== '' && $entry['name'] === '' && strtolower($name) !== $email) {
                $entry['name'] = $name;
            }
            if ($date && (! $entry['last'] || $date->gt($entry['last']))) {
                $entry['last'] = $date;
                $entry['box'] = $box;
            }
            $found[$email] = $entry;
        };

        // 1. Mails déjà connus de l'assistant (From/To/Cc des mails reçus, destinataires des mails envoyés).
        foreach (MailMessage::latest('received_at')->limit(2000)->get() as $m) {
            if ($m->direction === 'sortant') {
                if ($m->status === 'envoye') {
                    $add((string) $m->from_email, (string) $m->from_name, $m->box, $m->received_at);
                }

                continue;
            }
            $add((string) $m->from_email, (string) $m->from_name, $m->box, $m->received_at);
            foreach (array_merge((array) $m->to, (array) $m->cc) as $a) {
                $add((string) ($a['email'] ?? ''), (string) ($a['name'] ?? ''), $m->box, $m->received_at);
            }
        }

        // 2. Historique Gmail des boîtes (From/To/Cc), en lecture seule.
        $longest = $tokens;
        usort($longest, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($this->imapAddresses($longest[0]) as $a) {
            $add($a['email'], $a['name'], $a['box'], $a['date']);
        }

        // 3. Contacts Google (inactif tant que le branchement n'est pas configuré).
        foreach ($this->google->find($query) as $a) {
            $add($a['email'], $a['name'], $a['box'], null);
        }

        $list = array_values($found);
        if ($list === []) {
            return [];
        }
        // Un contact dont le nom correspond passe avant une simple correspondance de domaine.
        $named = array_filter($list, fn ($c) => $c['name_hits'] > 0);
        if ($named !== []) {
            $best = max(array_column($named, 'name_hits'));
            $list = array_values(array_filter($named, fn ($c) => $c['name_hits'] === $best));
        } else {
            $best = max(array_column($list, 'domain_hits'));
            $list = array_values(array_filter($list, fn ($c) => $c['domain_hits'] === $best));
        }

        usort($list, fn ($a, $b) => [$b['context'], $b['count'], $b['last']?->timestamp ?? 0]
            <=> [$a['context'], $a['count'], $a['last']?->timestamp ?? 0]);

        return array_map(fn ($c) => [
            'email' => $c['email'],
            'name' => $c['name'],
            'box' => $c['box'],
            'count' => $c['count'],
            'last' => $c['last']?->format('d/m/Y'),
        ], array_slice($list, 0, self::MAX_RESULTS));
    }

    /**
     * Adresses (From/To/Cc) des derniers mails Gmail qui contiennent ce terme.
     *
     * @return iterable<array{email: string, name: string, box: string, date: ?Carbon}>
     */
    protected function imapAddresses(string $term): iterable
    {
        $term = preg_replace("/[^a-z0-9@._'-]/", '', $term);
        if (strlen($term) < 2) {
            return [];
        }

        $out = [];
        foreach ((array) config('mailboxes.boxes') as $key => $box) {
            if (empty($box['password'])) {
                continue;
            }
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
                                $out[] = ['email' => $a['email'], 'name' => $a['name'], 'box' => $key, 'date' => $date];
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

        return $out;
    }

    /** @return list<string> adresses valides trouvées dans un texte, en minuscules */
    public static function extractEmails(string $text): array
    {
        preg_match_all('/[A-Za-z0-9._%+\'-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', $text, $m);

        return array_values(array_unique(array_filter(
            array_map(fn ($e) => strtolower(trim($e, '.')), $m[0]),
            fn ($e) => (bool) filter_var($e, FILTER_VALIDATE_EMAIL),
        )));
    }

    /** @return list<string> mots significatifs, sans accents ni ponctuation */
    public static function tokens(string $text): array
    {
        return array_values(array_unique(array_filter(
            self::words($text),
            fn ($w) => strlen($w) >= 2 && ! in_array($w, self::STOPWORDS, true),
        )));
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[^a-z0-9]+/', self::fold($text)) ?: [], fn ($w) => $w !== ''));
    }

    public static function fold(string $text): string
    {
        return strtolower(Str::ascii($text));
    }

    private static function prefixOfAny(string $token, array $words): bool
    {
        foreach ($words as $w) {
            if ($w !== '' && str_starts_with($w, $token)) {
                return true;
            }
        }

        return false;
    }

    private static function isRobot(string $email): bool
    {
        return (bool) preg_match('/^(no-?reply|ne-?pas-?repondre|donotreply|do-not-reply|mailer-daemon|postmaster|notifications?|bounce)/', $email);
    }

    private function lastBoxFor(string $email): string
    {
        return MailMessage::where('from_email', $email)->latest('received_at')->value('box')
            ?? (string) array_key_first((array) config('mailboxes.boxes'));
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
