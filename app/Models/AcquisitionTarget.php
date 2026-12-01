<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Entreprise repérée par la veille Rachat : une par SIREN, ou par annonce anonyme (listing_key). */
class AcquisitionTarget extends Model
{
    protected $guarded = [];

    protected $casts = [
        'details' => 'array',
        'enriched_at' => 'datetime',
        'triaged_at' => 'datetime',
        'dug_at' => 'datetime',
        'scored_at' => 'datetime',
    ];

    public function signals(): HasMany
    {
        return $this->hasMany(AcquisitionSignal::class);
    }
}
