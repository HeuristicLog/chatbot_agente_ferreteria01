<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsappConversation extends Model
{
    protected $fillable = [
        'company_id',
        'whatsapp_channel_id',
        'contact_phone',
        'contact_name',
        'last_message_preview',
        'last_message_at',
        'window_24h_expires_at',
        'unread_count',
        'status',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'window_24h_expires_at' => 'datetime',
        'unread_count' => 'integer',
    ];

    protected $appends = ['window_24h_open'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(WhatsappChannel::class, 'whatsapp_channel_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsappMessage::class, 'whatsapp_conversation_id');
    }

    public function getWindow24hOpenAttribute(): bool
    {
        return $this->window_24h_expires_at !== null && $this->window_24h_expires_at->isFuture();
    }
}
