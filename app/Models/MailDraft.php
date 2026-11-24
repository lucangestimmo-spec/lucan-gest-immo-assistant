<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MailDraft extends Model
{
    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime'];

    public function mail(): BelongsTo
    {
        return $this->belongsTo(MailMessage::class, 'mail_message_id');
    }

    /** Seule la dernière version encore proposée peut être envoyée. */
    public function isSendable(): bool
    {
        return $this->status === 'proposed'
            && $this->mail?->status === 'propose'
            && ! MailDraft::where('mail_message_id', $this->mail_message_id)->where('version', '>', $this->version)->exists();
    }
}
