<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Task extends Model
{
    public const OPEN_STATUSES = ['ouverte', 'bloquee'];

    protected $guarded = [];

    protected $casts = [
        'due_at' => 'datetime',
        'remind_at' => 'datetime',
        'ladder_start_at' => 'datetime',
        'last_relance_at' => 'datetime',
        'completed_at' => 'datetime',
        'has_time' => 'boolean',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function events(): HasMany
    {
        return $this->hasMany(TaskEvent::class);
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function log(string $type, array $payload = []): void
    {
        $this->events()->create(['type' => $type, 'payload' => $payload ?: null]);
    }

    /** Libellé court, ex. « #12 Appeler le notaire — jeu. 14/11 10h00 ». */
    public function label(): string
    {
        $due = '';
        if ($this->due_at) {
            $due = ' — '.$this->due_at->translatedFormat($this->has_time ? 'D d/m H\hi' : 'D d/m');
        }

        return "#{$this->id} {$this->title}{$due}";
    }
}
