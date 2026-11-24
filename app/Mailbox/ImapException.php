<?php

namespace App\Mailbox;

use RuntimeException;

class ImapException extends RuntimeException
{
    public bool $retryable = false;

    public static function network(string $message): self
    {
        $e = new self($message);
        $e->retryable = true;

        return $e;
    }
}
