<?php

namespace App\Mailbox;

/** Connexion TLS vers le serveur IMAP. Reprise de lucan-agent-mails. */
class TlsTransport implements Transport
{
    /** @var resource|null */
    private $stream;

    public function __construct(string $host, int $port, int $timeoutSeconds = 120)
    {
        $stream = @stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, 30);

        if ($stream === false) {
            throw ImapException::network("Connexion impossible à {$host}:{$port} ({$errno} {$errstr})");
        }

        stream_set_timeout($stream, $timeoutSeconds);
        $this->stream = $stream;
    }

    public function writeLine(string $line): void
    {
        $this->ensureOpen();

        if (@fwrite($this->stream, $line."\r\n") === false) {
            throw ImapException::network('Écriture impossible sur la connexion IMAP');
        }
    }

    public function readLine(): string
    {
        $this->ensureOpen();
        $line = fgets($this->stream);

        if ($line === false) {
            $this->failRead();
        }

        return $line;
    }

    public function readBytes(int $length): string
    {
        $this->ensureOpen();
        $data = '';

        while (strlen($data) < $length) {
            $chunk = fread($this->stream, $length - strlen($data));

            if ($chunk === false || ($chunk === '' && feof($this->stream))) {
                $this->failRead();
            }

            if ($chunk === '' && stream_get_meta_data($this->stream)['timed_out']) {
                $this->failRead();
            }

            $data .= $chunk;
        }

        return $data;
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    private function ensureOpen(): void
    {
        if ($this->stream === null) {
            throw ImapException::network('Connexion IMAP fermée');
        }
    }

    private function failRead(): never
    {
        $timedOut = $this->stream !== null && stream_get_meta_data($this->stream)['timed_out'];
        $this->close();

        throw ImapException::network($timedOut ? 'Délai dépassé en lecture IMAP' : 'Connexion IMAP interrompue');
    }
}
