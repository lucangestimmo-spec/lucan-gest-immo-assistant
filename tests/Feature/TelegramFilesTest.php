<?php

namespace Tests\Feature;

use App\Models\InboxMessage;
use App\Models\TelegramFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MailFixtures;
use Tests\TestCase;

/** 1. Tout document ou photo envoyé au bot est téléchargé (getFile) et conservé. */
class TelegramFilesTest extends TestCase
{
    use MailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
    }

    private function webhook(array $message): void
    {
        $this->postJson('/telegram/webhook', ['update_id' => 1, 'message' => $message + ['from' => ['id' => 42], 'chat' => ['id' => 42], 'date' => time()]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'secret-test'])->assertOk();
    }

    public function test_document_telecharge_conserve_et_confirme(): void
    {
        $this->webhook(['message_id' => 512, 'document' => ['file_id' => 'DOC1', 'file_unique_id' => 'U1', 'file_name' => 'BDV Mondragon.pdf', 'mime_type' => 'application/pdf', 'file_size' => 121437]]);

        $file = TelegramFile::sole();
        $this->assertSame('telecharge', $file->status);
        $this->assertSame('BDV Mondragon.pdf', $file->file_name);
        $this->assertSame(512, (int) $file->telegram_message_id);
        Storage::disk('local')->assertExists($file->path);
        $this->assertSame(400, $file->size);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/getFile') && $r['file_id'] === 'DOC1');
        $notice = $this->lastTelegram();
        $this->assertStringContainsString('📎 Fichier reçu et conservé : BDV Mondragon.pdf', $notice['text']);
        $this->assertNotNull($file->notice_message_id);
        // Sans légende, le Chef n'est pas appelé (plus de « je n'ai pas reçu le contenu »).
        $this->assertSame(0, $this->claudeCalls);
        $this->assertSame('fichier', InboxMessage::sole()->routed_to);
    }

    public function test_photo_la_plus_grande_taille_est_gardee(): void
    {
        $this->webhook(['message_id' => 600, 'photo' => [
            ['file_id' => 'SMALL', 'width' => 90, 'height' => 60, 'file_size' => 1000],
            ['file_id' => 'BIG', 'width' => 1280, 'height' => 960, 'file_size' => 200000],
            ['file_id' => 'MID', 'width' => 320, 'height' => 240, 'file_size' => 20000],
        ]]);

        $file = TelegramFile::sole();
        $this->assertSame('BIG', $file->file_id);
        $this->assertSame('photo', $file->kind);
        $this->assertSame('photo_600.jpg', $file->file_name);
        $this->assertSame('telecharge', $file->status);
    }

    public function test_document_avec_legende_passe_au_chef_avec_son_numero(): void
    {
        $this->webhook(['message_id' => 700, 'caption' => 'Envoie ça à Eva', 'document' => ['file_id' => 'DOC2', 'file_name' => 'devis.pdf', 'file_size' => 10]]);

        $file = TelegramFile::sole();
        $this->assertSame('telecharge', $file->status);
        $this->assertSame(1, $this->claudeCalls, 'Le Chef traite la légende.');
        $chefInput = $this->chefMessages;
        $this->assertStringContainsString("Document joint F{$file->id} « devis.pdf »", end($chefInput)['content']);
        $this->assertStringNotContainsString('Fichier reçu', $this->telegramMessages()->pluck('text')->implode("\n"));
    }

    public function test_echec_du_telechargement_signale(): void
    {
        $this->failGetFile = true;

        $this->webhook(['message_id' => 800, 'document' => ['file_id' => 'HUGE', 'file_name' => 'video.mov', 'file_size' => 50000000]]);

        $this->assertSame('erreur', TelegramFile::sole()->status);
        $this->assertStringContainsString('Je n\'ai pas pu récupérer « video.mov »', $this->lastTelegram()['text']);
    }

    public function test_autre_expediteur_ignore(): void
    {
        $this->postJson('/telegram/webhook', ['message' => ['message_id' => 1, 'from' => ['id' => 666], 'document' => ['file_id' => 'X', 'file_name' => 'a.pdf']]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'secret-test'])->assertOk();

        $this->assertSame(0, TelegramFile::count());
        Http::assertNothingSent();
    }
}
