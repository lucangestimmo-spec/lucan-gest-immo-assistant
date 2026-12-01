<?php

namespace Tests\Feature\Concerns;

use App\Models\InboxMessage;
use App\Models\MailMessage;
use App\Models\TelegramFile;
use App\Services\Claude;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Données et faux services partagés par les tests de l'agent Mails. */
trait MailFixtures
{
    /** Réponse du faux rédacteur (agent « mails-nouveau »). */
    public array $draftReply = ['objet' => 'Bon de visite Mondragon', 'corps' => "Bonjour Eva,\n\nVoici le bon de visite signé.\n\nBien cordialement,"];

    public int $claudeCalls = 0;

    public bool $failGetFile = false;

    /** Derniers messages transmis au Chef. */
    public array $chefMessages = [];

    protected function fakeServices(): void
    {
        Storage::fake('local');

        Http::fake(function (Request $request) {
            static $messageId = 900;
            $url = $request->url();
            if (str_contains($url, 'api.telegram.org/file/')) {
                return Http::response(str_repeat('%PDF', 100), 200);
            }
            if (str_ends_with($url, '/getFile') && $this->failGetFile) {
                return Http::response(['ok' => false, 'description' => 'file is too big'], 400);
            }
            if (str_ends_with($url, '/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_path' => 'documents/file_1.pdf']]);
            }
            if (str_contains($url, 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => ['message_id' => ++$messageId]]);
            }

            return Http::response('appel réseau inattendu : '.$url, 500);
        });

        $test = $this;
        $this->app->instance(Claude::class, new class($test) extends Claude
        {
            public function __construct(private $test) {}

            public function json(string $agent, string $model, string $system, string $prompt, int $maxTokens = 2048, array $toolDefinitions = []): array
            {
                $this->test->claudeCalls++;

                return $this->test->draftReply;
            }

            public function message(string $agent, string $model, string $system, array $messages, array $toolDefinitions = [], int $maxTokens = 2048): array
            {
                $this->test->claudeCalls++;
                $this->test->chefMessages = $messages;

                return ['content' => [['type' => 'text', 'text' => 'Réponse du Chef.']], 'stop_reason' => 'end_turn'];
            }
        });
    }

    /** @return Collection<int, array{text: string, buttons: array}> messages envoyés sur Telegram */
    protected function telegramMessages(): Collection
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/sendMessage'))
            ->map(fn ($pair) => [
                'text' => (string) $pair[0]['text'],
                'buttons' => collect($pair[0]['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->all(),
            ])
            ->values();
    }

    /** Dernier message Telegram contenant ce texte (l'ordre varie avec la file synchrone des tests). */
    protected function telegramWith(string $needle): array
    {
        $found = $this->telegramMessages()->filter(fn ($m) => str_contains($m['text'], $needle))->last();
        $this->assertNotNull($found, "Aucun message Telegram ne contient : {$needle}");

        return $found;
    }

    protected function lastTelegram(): array
    {
        return $this->telegramMessages()->last() ?? ['text' => '', 'buttons' => []];
    }

    protected function buttonData(array $message): array
    {
        return array_column($message['buttons'], 'callback_data');
    }

    /** Eva a écrit à Guillaume : elle est dans l'historique des boîtes. */
    protected function seedEva(): MailMessage
    {
        return MailMessage::create([
            'message_id' => Str::uuid().'@eraimmo.fr',
            'direction' => 'entrant',
            'box' => 'lucan_horizon',
            'from_email' => 'eva.mezatni@eraimmo.fr',
            'from_name' => 'Eva MEZATNI',
            'to' => [['name' => 'Guillaume', 'email' => 'lucan.horizon@gmail.com']],
            'cc' => [],
            'subject' => 'Bon de visite Mondragon',
            'received_at' => now()->subHour(),
            'body_text' => 'Je te joins le bon de visite à me retourner signé.',
            'status' => 'propose',
        ]);
    }

    protected function inbox(string $text, string $type = 'text', array $raw = []): InboxMessage
    {
        static $tgId = 500;

        return InboxMessage::create([
            'telegram_message_id' => $raw['message_id'] ?? ++$tgId,
            'type' => $type,
            'content' => $text !== '' ? $text : null,
            'raw' => $raw + ['message_id' => $tgId],
        ]);
    }

    /** Fichier reçu et déjà téléchargé (comme après DownloadTelegramFile). */
    protected function receivedFile(string $name = 'BDV Mondragon.pdf', int $size = 121437, ?InboxMessage $inbox = null): TelegramFile
    {
        $inbox ??= $this->inbox('', 'document', ['document' => ['file_name' => $name]]);
        $file = TelegramFile::create([
            'inbox_message_id' => $inbox->id,
            'telegram_message_id' => $inbox->telegram_message_id,
            'kind' => 'document',
            'file_id' => 'FILE-'.Str::random(6),
            'file_name' => $name,
            'mime_type' => 'application/pdf',
            'size' => $size,
            'status' => 'telecharge',
        ]);
        $path = "telegram/test/{$file->id}_{$name}";
        Storage::disk('local')->put($path, str_repeat('x', 64));
        $file->update(['path' => $path]);

        return $file;
    }
}
