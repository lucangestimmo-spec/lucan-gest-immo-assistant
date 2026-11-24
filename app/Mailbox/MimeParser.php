<?php

namespace App\Mailbox;

/**
 * Lecture d'un mail brut (RFC 5322 / MIME) sans dépendance :
 * en-têtes décodés, adresses, texte lisible (text/plain de préférence,
 * sinon HTML converti en texte). Les pièces jointes sont ignorées, seuls
 * leurs noms sont relevés.
 */
final class MimeParser
{
    /** @var array<string, string> en-têtes en minuscules, décodés */
    public array $headers = [];

    public string $text = '';

    /** @var list<string> */
    public array $attachments = [];

    private ?string $plain = null;

    private ?string $html = null;

    public static function parse(string $raw): self
    {
        $parser = new self;
        [$headerBlock, $body] = self::splitHeadersBody($raw);
        $rawHeaders = self::parseHeaderBlock($headerBlock);

        foreach ($rawHeaders as $name => $value) {
            $parser->headers[$name] = self::decodeHeader($value);
        }

        $parser->walk($rawHeaders, $body, 0);
        $parser->text = $parser->plain !== null && trim($parser->plain) !== ''
            ? self::cleanText($parser->plain)
            : self::htmlToText((string) $parser->html);

        return $parser;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** Identifiant sans chevrons. */
    public function messageId(): ?string
    {
        $value = $this->header('message-id');
        if (! $value) {
            return null;
        }

        return preg_match('/<([^<>\s]+)>/', $value, $m) ? $m[1] : trim($value, " <>\t");
    }

    /** @return list<string> identifiants (sans chevrons) des en-têtes References + In-Reply-To */
    public function references(): array
    {
        preg_match_all('/<([^<>\s]+)>/', ($this->header('references') ?? '').' '.($this->header('in-reply-to') ?? ''), $m);

        return array_values(array_unique($m[1]));
    }

    /** @return list<array{email: string, name: string}> */
    public function addresses(string $header): array
    {
        return self::parseAddresses($this->header($header) ?? '');
    }

    /** @return array{email: string, name: string}|null */
    public function from(): ?array
    {
        return $this->addresses('from')[0] ?? null;
    }

    /* ---------------------------------------------------------------- */

    /** @param array<string, string> $headers en-têtes bruts (non décodés) de la partie */
    private function walk(array $headers, string $body, int $depth): void
    {
        if ($depth > 10) {
            return;
        }

        $contentType = strtolower($headers['content-type'] ?? 'text/plain');
        $mime = trim(strtok($contentType, ';') ?: 'text/plain');
        $disposition = strtolower($headers['content-disposition'] ?? '');

        if (str_starts_with($mime, 'multipart/')) {
            $boundary = self::param($headers['content-type'] ?? '', 'boundary');
            if ($boundary === null) {
                return;
            }
            foreach (self::splitMultipart($body, $boundary) as $part) {
                [$partHeaderBlock, $partBody] = self::splitHeadersBody($part);
                $this->walk(self::parseHeaderBlock($partHeaderBlock), $partBody, $depth + 1);
            }

            return;
        }

        $filename = self::param($headers['content-disposition'] ?? '', 'filename') ?? self::param($headers['content-type'] ?? '', 'name');
        if (str_starts_with($disposition, 'attachment') || ($filename !== null && ! str_starts_with($mime, 'text/'))) {
            if ($filename !== null) {
                $this->attachments[] = self::decodeHeader($filename);
            }

            return;
        }

        if ($mime === 'message/rfc822') {
            return;
        }

        if ($mime !== 'text/plain' && $mime !== 'text/html') {
            return;
        }

        $decoded = self::decodeBody($body, strtolower(trim($headers['content-transfer-encoding'] ?? '')));
        $decoded = self::toUtf8($decoded, self::param($headers['content-type'] ?? '', 'charset'));

        if ($mime === 'text/plain' && $this->plain === null) {
            $this->plain = $decoded;
        } elseif ($mime === 'text/html' && $this->html === null) {
            $this->html = $decoded;
        }
    }

    /** @return array{0: string, 1: string} */
    private static function splitHeadersBody(string $raw): array
    {
        $raw = ltrim($raw, "\r\n");
        if (preg_match("/\r?\n\r?\n/", $raw, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1];

            return [substr($raw, 0, $pos), substr($raw, $pos + strlen($m[0][0]))];
        }

        return [$raw, ''];
    }

    /** @return array<string, string> premier exemplaire de chaque en-tête, nom en minuscules */
    private static function parseHeaderBlock(string $block): array
    {
        $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $block);
        $headers = [];
        foreach (preg_split("/\r?\n/", (string) $unfolded) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            if ($name !== '' && ! isset($headers[$name])) {
                $headers[$name] = trim($value);
            }
        }

        return $headers;
    }

    /** @return list<string> */
    private static function splitMultipart(string $body, string $boundary): array
    {
        $parts = preg_split('/\r?\n?--'.preg_quote($boundary, '/').'(?:--)?[ \t]*\r?\n?/', $body);
        if ($parts === false) {
            return [];
        }
        array_shift($parts); // préambule

        return array_values(array_filter($parts, fn ($p) => trim($p) !== ''));
    }

    private static function param(string $header, string $name): ?string
    {
        // RFC 2231 simple (filename*=UTF-8''nom)
        if (preg_match('/'.$name.'\*=([^\']*)\'[^\']*\'([^;]+)/i', $header, $m)) {
            return self::toUtf8(rawurldecode(trim($m[2], ' "')), $m[1] ?: 'UTF-8');
        }
        if (preg_match('/'.$name.'\s*=\s*"([^"]*)"/i', $header, $m) || preg_match('/'.$name.'\s*=\s*([^;\s]+)/i', $header, $m)) {
            return $m[1];
        }

        return null;
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body), false),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    public static function decodeHeader(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return self::toUtf8($value, null);
        }
        // Les espaces entre deux mots encodés adjacents ne comptent pas (RFC 2047).
        $value = preg_replace('/\?=\s+=\?/', '?==?', $value);
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($decoded === false || $decoded === '') {
            $decoded = mb_decode_mimeheader($value);
        }

        return trim($decoded);
    }

    private static function toUtf8(string $text, ?string $charset): string
    {
        $charset = strtoupper(trim((string) $charset, " \"'"));
        if ($charset === '' || $charset === 'UTF-8' || $charset === 'US-ASCII') {
            return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if ($charset === 'ISO-8859-1' || $charset === 'LATIN1') {
            $charset = 'Windows-1252';
        }
        $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
        if (! is_string($converted) || $converted === '') {
            $converted = @iconv($charset, 'UTF-8//IGNORE', $text);
        }

        return is_string($converted) && $converted !== '' ? $converted : $text;
    }

    public static function htmlToText(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<br\s*/?>#i', "\n", (string) $html);
        $html = preg_replace('#</(p|div|tr|li|h[1-6]|table|blockquote)>#i', "\n", (string) $html);
        $html = preg_replace('#<li\b[^>]*>#i', '- ', (string) $html);
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::cleanText($text);
    }

    private static function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", (string) $text);

        return trim((string) $text);
    }

    /** @return list<array{email: string, name: string}> */
    public static function parseAddresses(string $value): array
    {
        $result = [];
        $current = '';
        $inQuotes = false;
        $depth = 0;
        foreach (str_split($value) as $char) {
            if ($char === '"') {
                $inQuotes = ! $inQuotes;
            } elseif (! $inQuotes && $char === '<') {
                $depth++;
            } elseif (! $inQuotes && $char === '>') {
                $depth = max(0, $depth - 1);
            }
            if ($char === ',' && ! $inQuotes && $depth === 0) {
                $result[] = $current;
                $current = '';

                continue;
            }
            $current .= $char;
        }
        $result[] = $current;

        $addresses = [];
        foreach ($result as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (preg_match('/^(.*)<([^<>]+@[^<>]+)>\s*$/', $item, $m)) {
                $addresses[] = ['email' => strtolower(trim($m[2])), 'name' => trim($m[1], " \"'\t")];
            } elseif (preg_match('/([^\s<>"]+@[^\s<>"]+)/', $item, $m)) {
                $addresses[] = ['email' => strtolower(trim($m[1])), 'name' => ''];
            }
        }

        return $addresses;
    }
}
