<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class UserFavorite extends Model
{
    protected $fillable = [
        'uid', 'company_id', 'user_id', 'favorable_type', 'favorable_id', 'lexo_rank', 'pinned_at',
    ];

    protected $casts = ['pinned_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->uid = $m->uid ?: (string) Str::uuid());
    }
}
