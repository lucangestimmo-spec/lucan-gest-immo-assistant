<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StrategyVersion extends Model
{
    protected $guarded = [];

    protected $casts = [
        'validated_at' => 'datetime',
    ];

    public static function active(): ?self
    {
        return static::where('status', 'active')->latest('version')->first();
    }

    public function idea(): BelongsTo
    {
        return $this->belongsTo(Idea::class);
    }

    /** Passe cette proposition en version active ; l'ancienne devient « superseded ». */
    public function activate(): void
    {
        static::where('status', 'active')->update(['status' => 'superseded']);

        $this->update([
            'status' => 'active',
            'version' => (int) static::max('version') + 1,
            'validated_at' => now(),
        ]);
    }
}
