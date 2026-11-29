<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** Instantané du Mac (compteurs, statuts, dates ; jamais de texte libre), contrat version 1. */
class MacSnapshot extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'generated_at' => 'datetime',
        'received_at' => 'datetime',
        'payload' => 'array',
    ];

    public static function latestReceived(): ?self
    {
        return static::latest('received_at')->latest('id')->first();
    }

    public function prunable(): Builder
    {
        return static::where('received_at', '<', now()->subDays((int) config('assistant.mac_snapshot.keep_days', 14)));
    }
}
