<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Entreprise repérée par la veille Rachat : une par SIREN, ou par annonce anonyme (listing_key). */
class AcquisitionTarget extends Model
{
    /** Seules les entreprises à vendre ou à reprendre sont analysées d'office (tri, site, fouille, fiche). */
    public const FOR_SALE = ['difficulte', 'a_vendre'];

    protected $guarded = [];

    protected $casts = [
        'details' => 'array',
        'enriched_at' => 'datetime',
        'triaged_at' => 'datetime',
        'dug_at' => 'datetime',
        'scored_at' => 'datetime',
    ];

    /** @param  Builder<self>  $query */
    public function scopeForSale(Builder $query): void
    {
        $query->whereIn('type', self::FOR_SALE);
    }

    public function signals(): HasMany
    {
        return $this->hasMany(AcquisitionSignal::class);
    }
}
