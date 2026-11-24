<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Idea extends Model
{
    protected $guarded = [];

    protected $casts = [
        'reusable_assets' => 'array',
        'evaluated_at' => 'datetime',
    ];

    public function inboxMessage(): BelongsTo
    {
        return $this->belongsTo(InboxMessage::class);
    }

    public function label(): string
    {
        $score = $this->score !== null ? " ({$this->score}/10)" : '';

        return "#{$this->id} ".($this->title ?: str($this->content)->limit(60)).$score;
    }
}
