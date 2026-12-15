<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WhatsappMessage extends Model
{
    protected $fillable = [
        'uid', 'company_id', 'whatsapp_conversation_id', 'sender_user_id',
        'wamid', 'direction', 'is_private_note', 'type', 'body', 'template_name',
        'media_r2_key', 'media_mime', 'media_size_bytes', 'media_duration_seconds',
        'delivery_status', 'response_time_seconds', 'error_code',
        'sent_at', 'delivered_at', 'read_at',
    ];

    protected $casts = [
        'is_private_note' => 'boolean',
        'media_size_bytes' => 'integer',
        'media_duration_seconds' => 'integer',
        'response_time_seconds' => 'integer',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->uid = $m->uid ?: (string) Str::uuid());
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversation::class, 'whatsapp_conversation_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
