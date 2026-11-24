<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InboxMessage extends Model
{
    protected $guarded = [];

    protected $casts = [
        'raw' => 'array',
        'processed_at' => 'datetime',
    ];
}
