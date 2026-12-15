<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SlaPolicy extends Model
{
    protected $fillable = [
        'uid', 'company_id', 'name', 'priority',
        'first_response_target_seconds', 'next_response_target_seconds',
        'resolution_target_seconds', 'is_default',
    ];

    protected $casts = [
        'first_response_target_seconds' => 'integer',
        'next_response_target_seconds' => 'integer',
        'resolution_target_seconds' => 'integer',
        'is_default' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->uid = $m->uid ?: (string) Str::uuid());
    }
}
