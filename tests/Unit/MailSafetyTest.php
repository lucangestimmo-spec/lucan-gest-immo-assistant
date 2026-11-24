<?php

namespace Tests\Unit;

use App\Mailbox\ImapException;
use App\Mailbox\ReaderMailbox;
use PHPUnit\Framework\TestCase;

/**
 * Garde-fous de l'agent Réponses. Ces tests doivent rester verts :
 * en cas d'échec, on corrige le code, on n'assouplit jamais le test.
 */
class MailSafetyTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function forbidden(): array
    {
        return [
            'STORE' => ['UID STORE', '12 +FLAGS (\\Deleted)'],
            'SELECT' => ['SELECT', '"INBOX"'],
            'APPEND' => ['APPEND', '"INBOX" {10}'],
            'EXPUNGE' => ['EXPUNGE', ''],
            'COPY' => ['UID COPY', '12 "[Gmail]/Corbeille"'],
            'MOVE' => ['UID MOVE', '12 "[Gmail]/Corbeille"'],
            'BODY sans PEEK' => ['UID FETCH', '12 (BODY[])'],
            'RFC822' => ['UID FETCH', '12 (RFC822)'],
            'FLAGS' => ['UID FETCH', '12 (FLAGS)'],
            'recherche libre' => ['UID SEARCH', 'ALL'],
            'injection' => ['UID SEARCH', "SINCE 01-Jan-2026\r\nA1 STORE 1 +FLAGS (\\Deleted)"],
            'recherche contact incohérente' => ['UID SEARCH', 'OR FROM "doremus" TO "autre"'],
            'recherche contact avec guillemet' => ['UID SEARCH', 'OR FROM "a" ALL "a" TO "a"'],
            'recherche contact Cc incohérente' => ['UID SEARCH', 'OR OR FROM "eva" TO "eva" CC "autre"'],
            'recherche contact Cc injection' => ['UID SEARCH', 'OR OR FROM "eva" TO "eva" CC "eva" ALL'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('forbidden')]
    public function test_imap_refuse_toute_ecriture(string $command, string $arguments): void
    {
        $this->expectException(ImapException::class);
        ReaderMailbox::assertAllowed($command, $arguments);
    }

    public function test_imap_autorise_la_lecture_sans_marquer_lu(): void
    {
        ReaderMailbox::assertAllowed('UID FETCH', '12 (UID BODY.PEEK[])');
        ReaderMailbox::assertAllowed('UID SEARCH', 'SINCE 15-Nov-2026');
        ReaderMailbox::assertAllowed('UID SEARCH', 'X-GM-THRID 1784');
        ReaderMailbox::assertAllowed('UID SEARCH', 'OR FROM "doremus" TO "doremus"');
        ReaderMailbox::assertAllowed('UID SEARCH', 'OR OR FROM "eva" TO "eva" CC "eva"');
        $this->assertTrue(true);
    }

    public function test_un_seul_point_d_envoi(): void
    {
        $app = dirname(__DIR__, 2).'/app';
        $smtp = [];
        $sendCalls = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            $relative = str_replace($app.'/', '', $file->getPathname());
            if (preg_match('/EsmtpTransport|SmtpTransport|Mail::(raw|send|to)\(|(?<!function )(?<![\w>:$])mail\(/', $code)) {
                $smtp[] = $relative;
            }
            if (str_contains($code, '->sender->send(')) {
                $sendCalls[] = $relative;
            }
        }

        $this->assertSame(['Mailbox/MailSender.php'], $smtp, 'Seul MailSender peut ouvrir une connexion SMTP.');
        $this->assertSame(['Mailbox/MailActions.php'], $sendCalls, 'Seul le bouton « Envoyer » (MailActions) peut déclencher un envoi.');
    }
}
