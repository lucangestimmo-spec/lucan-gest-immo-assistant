<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** Document ou photo envoyé au bot Telegram, conservé sur le disque « local ». */
class TelegramFile extends Model
{
    protected $guarded = [];

    protected $casts = ['size' => 'integer'];

    public function inboxMessage(): BelongsTo
    {
        return $this->belongsTo(InboxMessage::class);
    }

    public function isDownloaded(): bool
    {
        return $this->status === 'telecharge' && $this->path && Storage::disk('local')->exists($this->path);
    }

    public function absolutePath(): string
    {
        return Storage::disk('local')->path((string) $this->path);
    }

    /** « plan.pdf (1,2 Mo) » */
    public function label(): string
    {
        return $this->file_name.' ('.self::humanSize((int) $this->size).')';
    }

    public static function humanSize(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => str_replace('.', ',', (string) round($bytes / 1048576, 1)).' Mo',
            $bytes >= 1024 => round($bytes / 1024).' Ko',
            default => $bytes.' o',
        };
    }

    /**
     * Lit le document ou la plus grande photo d'un message Telegram.
     *
     * @return array{kind: string, file_id: string, file_unique_id: ?string, file_name: string, mime_type: ?string, size: ?int}|null
     */
    public static function metaFromMessage(array $message): ?array
    {
        if (isset($message['document']['file_id'])) {
            $d = $message['document'];

            return [
                'kind' => 'document',
                'file_id' => $d['file_id'],
                'file_unique_id' => $d['file_unique_id'] ?? null,
                'file_name' => self::safeName($d['file_name'] ?? 'document_'.($message['message_id'] ?? '')),
                'mime_type' => $d['mime_type'] ?? null,
                'size' => $d['file_size'] ?? null,
            ];
        }

        if (! empty($message['photo']) && is_array($message['photo'])) {
            $sizes = $message['photo'];
            usort($sizes, fn ($a, $b) => (($a['width'] ?? 0) * ($a['height'] ?? 0)) <=> (($b['width'] ?? 0) * ($b['height'] ?? 0)));
            $p = end($sizes);

            return [
                'kind' => 'photo',
                'file_id' => $p['file_id'],
                'file_unique_id' => $p['file_unique_id'] ?? null,
                'file_name' => 'photo_'.($message['message_id'] ?? 'telegram').'.jpg',
                'mime_type' => 'image/jpeg',
                'size' => $p['file_size'] ?? null,
            ];
        }

        return null;
    }

    public static function safeName(string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\/\\\\:*?"<>|]+/', '_', $name), ' .');

        return mb_substr($name !== '' ? $name : 'fichier', 0, 180);
    }
}
