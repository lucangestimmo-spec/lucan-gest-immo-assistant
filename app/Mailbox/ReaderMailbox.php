<?php

namespace App\Mailbox;

use Closure;
use DateTimeInterface;

/**
 * Accès IMAP de l'assistant, en LECTURE SEULE STRICTE (même principe que
 * ReadOnlyMailbox de lucan-agent-mails) :
 * - dossiers ouverts avec EXAMINE uniquement ;
 * - contenus lus avec BODY.PEEK : aucun mail ne passe en « lu » ;
 * - toute commande passe par send(), qui refuse tout ce qui n'est pas dans
 *   les listes blanches ci-dessous.
 *
 * L'envoi d'une réponse validée ne passe JAMAIS par ici (voir MailSender, SMTP).
 */
final class ReaderMailbox
{
    public const ALLOWED_COMMANDS = ['CAPABILITY', 'LOGIN', 'LIST', 'EXAMINE', 'UID SEARCH', 'UID FETCH', 'LOGOUT'];

    public const ALLOWED_FETCH_ITEMS = [
        'UID',
        'X-GM-THRID',
        'X-GM-LABELS',
        'INTERNALDATE',
        'BODY.PEEK[HEADER.FIELDS (...)]',
        'BODY.PEEK[]',
    ];

    private ?Transport $transport = null;

    private int $tagCounter = 0;

    private ?string $examined = null;

    /** @var Closure(): Transport */
    private Closure $transportFactory;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $password,
        ?Closure $transportFactory = null,
    ) {
        $this->transportFactory = $transportFactory ?? fn (): Transport => new TlsTransport($this->host, $this->port);
    }

    public static function forBox(string $key): self
    {
        $box = config("mailboxes.boxes.{$key}");
        if (! $box || empty($box['password'])) {
            throw new ImapException("Boîte {$key} non configurée ou mot de passe manquant dans .env");
        }

        return new self(config('mailboxes.imap_host'), (int) config('mailboxes.imap_port'), $box['address'], $box['password']);
    }

    public function connect(): void
    {
        $this->logout();
        $this->transport = ($this->transportFactory)();
        $this->tagCounter = 0;
        $this->examined = null;

        $greeting = $this->transport->readLine();
        if (! str_starts_with($greeting, '* OK')) {
            $this->transport->close();
            $this->transport = null;
            throw new ImapException('Accueil IMAP inattendu : '.trim($greeting));
        }

        $login = $this->send('LOGIN', self::quote($this->username).' '.self::quote(str_replace(' ', '', $this->password)), false);
        if ($login['status'] !== 'OK') {
            throw new ImapException("Connexion refusée pour {$this->username} : vérifiez le mot de passe d'application.");
        }
    }

    /** Nom IMAP du dossier spécial (\All, \Sent…), quelle que soit la langue de Gmail. */
    public function specialFolder(string $attribute): ?string
    {
        foreach ($this->send('LIST', '"" "*"')['untagged'] as $line) {
            $tokens = ResponseParser::parse($line);
            if (($tokens[1] ?? null) === 'LIST' && is_array($tokens[2] ?? null) && isset($tokens[4])) {
                foreach ($tokens[2] as $attr) {
                    if (strcasecmp((string) $attr, $attribute) === 0) {
                        return (string) $tokens[4];
                    }
                }
            }
        }

        return null;
    }

    public function examine(string $folder): void
    {
        $response = $this->send('EXAMINE', self::quote($folder));
        if (! str_contains(strtoupper($response['tagged']), '[READ-ONLY]')) {
            $this->logout();
            throw new ImapException("Lecture seule non confirmée pour {$folder} : arrêt.");
        }
        $this->examined = $folder;
    }

    /** @return list<int> */
    public function searchSince(DateTimeInterface $date): array
    {
        return $this->search('SINCE '.$date->format('d-M-Y'));
    }

    /**
     * Mails dont l'expéditeur ou un destinataire contient ce terme (nom ou adresse).
     *
     * @return list<int>
     */
    public function searchContact(string $term): array
    {
        $q = self::quote($term);

        return $this->search("OR OR FROM {$q} TO {$q} CC {$q}");
    }

    /** @return list<int> */
    public function searchThread(string $threadId): array
    {
        return $this->search('X-GM-THRID '.$threadId);
    }

    /**
     * @param  list<int>  $uids
     * @return list<array{uid: int, thrid: string, labels: list<string>, internaldate: string, headers: string}>
     */
    public function fetchMeta(array $uids): array
    {
        $this->requireExamined();
        if ($uids === []) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($uids, 200) as $chunk) {
            foreach ($this->fetchPairs(self::uidSet($chunk).' (UID X-GM-THRID X-GM-LABELS INTERNALDATE BODY.PEEK[HEADER.FIELDS (MESSAGE-ID FROM TO CC DATE SUBJECT)])') as $data) {
                if (! isset($data['UID'])) {
                    continue;
                }
                $rows[] = [
                    'uid' => (int) $data['UID'],
                    'thrid' => (string) ($data['X-GM-THRID'] ?? ''),
                    'labels' => self::decodeLabels($data['X-GM-LABELS'] ?? []),
                    'internaldate' => (string) ($data['INTERNALDATE'] ?? ''),
                    'headers' => (string) ($data['BODY'] ?? ''),
                ];
            }
        }

        return $rows;
    }

    /** Mail complet, lu sans le marquer comme lu. */
    public function fetchRaw(int $uid): string
    {
        $this->requireExamined();
        foreach ($this->fetchPairs("{$uid} (UID BODY.PEEK[])") as $data) {
            if (isset($data['BODY']) && is_string($data['BODY'])) {
                return $data['BODY'];
            }
        }

        throw new ImapException("Contenu du mail {$uid} absent de la réponse du serveur.");
    }

    public function logout(): void
    {
        if ($this->transport === null) {
            return;
        }

        try {
            $this->send('LOGOUT');
        } catch (ImapException) {
            // Connexion déjà perdue.
        } finally {
            $this->transport?->close();
            $this->transport = null;
            $this->examined = null;
        }
    }

    /** @return list<int> */
    private function search(string $criteria): array
    {
        $this->requireExamined();
        $uids = [];
        foreach ($this->send('UID SEARCH', $criteria)['untagged'] as $line) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) as $uid) {
                    $uids[] = (int) $uid;
                }
            }
        }
        sort($uids);

        return $uids;
    }

    /** @return list<array<string, mixed>> */
    private function fetchPairs(string $arguments): array
    {
        $rows = [];
        foreach ($this->send('UID FETCH', $arguments)['untagged'] as $line) {
            $tokens = ResponseParser::parse($line);
            if (($tokens[2] ?? null) !== 'FETCH' || ! is_array($tokens[3] ?? null)) {
                continue;
            }
            $data = [];
            for ($i = 0; $i + 1 < count($tokens[3]); $i += 2) {
                $key = strtoupper((string) $tokens[3][$i]);
                $data[$key === 'BODY[]' || str_starts_with($key, 'BODY[HEADER') ? 'BODY' : $key] = $tokens[3][$i + 1];
            }
            $rows[] = $data;
        }

        return $rows;
    }

    /** @return array{status: string, tagged: string, untagged: list<string>} */
    private function send(string $command, string $arguments = '', bool $throwOnFailure = true): array
    {
        self::assertAllowed($command, $arguments);

        if ($this->transport === null) {
            throw ImapException::network('Non connecté au serveur IMAP');
        }

        $tag = sprintf('R%04d', ++$this->tagCounter);
        $this->transport->writeLine(trim("{$tag} {$command} {$arguments}"));

        $untagged = [];
        while (true) {
            $line = $this->readFullLine();

            if (str_starts_with($line, $tag.' ')) {
                $status = strtoupper((string) strtok(substr($line, strlen($tag) + 1), ' '));
                if ($throwOnFailure && $status !== 'OK') {
                    throw new ImapException("Le serveur a refusé {$command} : ".trim(substr($line, strlen($tag) + 1)));
                }

                return ['status' => $status, 'tagged' => trim($line), 'untagged' => $untagged];
            }

            if (str_starts_with($line, '+')) {
                throw new ImapException("Demande de suite inattendue après {$command}");
            }

            $untagged[] = $line;
        }
    }

    /** Garde-fou : liste blanche des commandes, des recherches et des éléments de FETCH. */
    public static function assertAllowed(string $command, string $arguments): void
    {
        if (! in_array($command, self::ALLOWED_COMMANDS, true)) {
            throw new ImapException("Commande IMAP interdite : {$command}");
        }

        if (preg_match('/[\r\n\0]/', $command.$arguments)) {
            throw new ImapException('Retour à la ligne interdit dans une commande IMAP');
        }

        if ($command === 'UID SEARCH' && ! preg_match('/^(SINCE \d{2}-[A-Z][a-z]{2}-\d{4}|X-GM-THRID \d+|OR FROM "([A-Za-z0-9@._\'-]{2,60})" TO "\2"|OR OR FROM "([A-Za-z0-9@._\'-]{2,60})" TO "\3" CC "\3")$/', $arguments)) {
            throw new ImapException("Recherche IMAP non autorisée : {$arguments}");
        }

        if ($command === 'UID FETCH') {
            if (preg_match('/\bBODY\[|\bBINARY\[|\bRFC822(?!\.SIZE\b)/i', $arguments)) {
                throw new ImapException('FETCH sans PEEK interdit (marquerait le mail comme lu)');
            }
            if (! preg_match('/^[0-9]+(?::[0-9]+)?(?:,[0-9]+(?::[0-9]+)?)* \((.*)\)$/', $arguments, $m)) {
                throw new ImapException('FETCH mal formé : refusé');
            }
            $items = preg_replace('/BODY\.PEEK\[HEADER\.FIELDS \([A-Z0-9-]+(?: [A-Z0-9-]+)*\)\]/', 'BODY.PEEK[HEADER.FIELDS (...)]', $m[1]);
            foreach (preg_split('/ (?![^\[]*\])/', $items) as $item) {
                if (! in_array($item, self::ALLOWED_FETCH_ITEMS, true)) {
                    throw new ImapException("Élément de FETCH interdit : {$item}");
                }
            }
        }
    }

    private function readFullLine(): string
    {
        $line = $this->transport->readLine();

        while (preg_match('/\{(\d+)\+?\}\r\n$/', $line, $m)) {
            $line .= $this->transport->readBytes((int) $m[1]);
            $line .= $this->transport->readLine();
        }

        return $line;
    }

    private function requireExamined(): void
    {
        if ($this->examined === null) {
            throw new ImapException('Aucun dossier ouvert : appelez examine() avant.');
        }
    }

    private static function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /** @return list<string> */
    private static function decodeLabels(mixed $labels): array
    {
        return array_values(array_map(
            fn ($l) => str_contains((string) $l, '&') ? (string) mb_convert_encoding((string) $l, 'UTF-8', 'UTF7-IMAP') : (string) $l,
            (array) $labels,
        ));
    }

    /** @param list<int> $uids */
    private static function uidSet(array $uids): string
    {
        sort($uids);
        $ranges = [];
        $start = $end = null;
        foreach ($uids as $uid) {
            if ($start === null) {
                $start = $end = $uid;
            } elseif ($uid === $end + 1) {
                $end = $uid;
            } elseif ($uid !== $end) {
                $ranges[] = $start === $end ? (string) $start : "{$start}:{$end}";
                $start = $end = $uid;
            }
        }
        if ($start !== null) {
            $ranges[] = $start === $end ? (string) $start : "{$start}:{$end}";
        }

        return implode(',', $ranges);
    }
}
