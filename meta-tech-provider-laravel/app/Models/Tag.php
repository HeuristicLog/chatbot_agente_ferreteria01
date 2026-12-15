<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Tag extends Model
{
    protected $fillable = [
        'uid', 'company_id', 'scope', 'user_id', 'name', 'slug', 'color', 'description', 'lexo_rank',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->uid = $m->uid ?: (string) Str::uuid();
            $m->slug = $m->slug ?: Str::slug($m->name);
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
