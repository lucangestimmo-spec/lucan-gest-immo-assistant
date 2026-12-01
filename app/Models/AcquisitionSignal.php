<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Publication vue par la veille Rachat (BODACC, offre de reprise, annonce reçue par mail), enregistrée une seule fois. */
class AcquisitionSignal extends Model
{
    protected $guarded = [];

    protected $casts = [
        'details' => 'array',
        'published_at' => 'datetime',
        'watched' => 'boolean',
    ];

    public function target(): BelongsTo
    {
        return $this->belongsTo(AcquisitionTarget::class, 'acquisition_target_id');
    }
}
