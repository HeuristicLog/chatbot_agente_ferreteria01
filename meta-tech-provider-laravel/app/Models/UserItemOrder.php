<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class UserItemOrder extends Model
{
    protected $fillable = [
        'uid', 'company_id', 'user_id', 'orderable_type', 'orderable_id', 'group_key', 'lexo_rank',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->uid = $m->uid ?: (string) Str::uuid());
    }
}
