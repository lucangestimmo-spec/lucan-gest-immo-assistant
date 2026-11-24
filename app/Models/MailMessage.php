<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MailMessage extends Model
{
    protected $guarded = [];

    protected $casts = [
        'seen_in' => 'array',
        'to' => 'array',
        'cc' => 'array',
        'labels' => 'array',
        'task_ids' => 'array',
        'received_at' => 'datetime',
        'urgent' => 'boolean',
        'needs_reply' => 'boolean',
    ];

    public function drafts(): HasMany
    {
        return $this->hasMany(MailDraft::class);
    }

    public function latestDraft(): HasOne
    {
        return $this->hasOne(MailDraft::class)->latestOfMany('version');
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class);
    }

    public function boxAddress(): string
    {
        return (string) config("mailboxes.boxes.{$this->box}.address");
    }

    public function sender(): string
    {
        return $this->from_name ? "{$this->from_name} <{$this->from_email}>" : (string) $this->from_email;
    }
}
