<?php

namespace App\Mailbox;

/**
 * Découpe une réponse IMAP brute (littéraux {n} inclus) en jetons :
 * listes entre parenthèses -> tableaux, atomes / chaînes / littéraux -> string,
 * NIL -> null. Repris de lucan-agent-mails.
 */
class ResponseParser
{
    private string $raw;

    private int $pos;

    private int $length;

    /** @return array<int, mixed> */
    public static function parse(string $raw): array
    {
        $parser = new self;
        $parser->raw = rtrim($raw, "\r\n");
        $parser->pos = 0;
        $parser->length = strlen($parser->raw);

        return $parser->readItems(false);
    }

    /** @return array<int, mixed> */
    private function readItems(bool $insideList): array
    {
        $items = [];

        while ($this->pos < $this->length) {
            $char = $this->raw[$this->pos];

            if ($char === ' ' || $char === "\r" || $char === "\n") {
                $this->pos++;

                continue;
            }

            if ($char === ')') {
                $this->pos++;
                if ($insideList) {
                    return $items;
                }

                continue;
            }

            if ($char === '(') {
                $this->pos++;
                $items[] = $this->readItems(true);

                continue;
            }

            if ($char === '"') {
                $items[] = $this->readQuoted();

                continue;
            }

            if ($char === '{' && preg_match('/\G\{(\d+)\+?\}\r\n/', $this->raw, $m, 0, $this->pos)) {
                $this->pos += strlen($m[0]);
                $items[] = substr($this->raw, $this->pos, (int) $m[1]);
                $this->pos += (int) $m[1];

                continue;
            }

            $atom = $this->readAtom();
            $items[] = strtoupper($atom) === 'NIL' ? null : $atom;
        }

        return $items;
    }

    private function readQuoted(): string
    {
        $this->pos++;
        $value = '';

        while ($this->pos < $this->length) {
            $char = $this->raw[$this->pos++];

            if ($char === '\\' && $this->pos < $this->length) {
                $value .= $this->raw[$this->pos++];

                continue;
            }

            if ($char === '"') {
                return $value;
            }

            $value .= $char;
        }

        return $value;
    }

    private function readAtom(): string
    {
        $start = $this->pos;
        $depth = 0;

        while ($this->pos < $this->length) {
            $char = $this->raw[$this->pos];

            if ($char === '[') {
                $depth++;
            } elseif ($char === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && ($char === ' ' || $char === '(' || $char === ')' || $char === "\r" || $char === "\n")) {
                break;
            }

            $this->pos++;
        }

        return substr($this->raw, $start, $this->pos - $start);
    }
}
