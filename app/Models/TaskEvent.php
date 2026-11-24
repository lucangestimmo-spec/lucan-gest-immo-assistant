<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskEvent extends Model
{
    protected $guarded = [];

    protected $casts = ['payload' => 'array'];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
