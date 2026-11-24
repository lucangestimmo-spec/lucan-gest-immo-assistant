<?php

namespace App\Mailbox;

/** Canal brut vers le serveur IMAP. Repris de lucan-agent-mails. */
interface Transport
{
    public function writeLine(string $line): void;

    /** Lit une ligne complète, CRLF inclus. */
    public function readLine(): string;

    /** Lit exactement $length octets (contenu d'un littéral {n}). */
    public function readBytes(int $length): string;

    public function close(): void;
}
