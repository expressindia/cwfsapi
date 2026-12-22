<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    protected $fillable = [

        'provider',

        'webhook_id',

        'topic',

        'payload',

        'processed_at',

        'attempts',

        'next_attempt_at',

        'last_error',

    ];

    protected $casts = [

        'payload' => 'array',

        'processed_at' => 'datetime',

        'next_attempt_at' => 'datetime',

    ];
}