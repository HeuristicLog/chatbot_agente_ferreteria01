<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Taggable extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'company_id', 'tag_id', 'taggable_type', 'taggable_id', 'tagged_by_user_id', 'created_at',
    ];

    protected $casts = ['created_at' => 'datetime'];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }
}
