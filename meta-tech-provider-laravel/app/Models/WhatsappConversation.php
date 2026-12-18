<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WhatsappConversation extends Model
{
    protected $fillable = [
        'uid', 'company_id', 'whatsapp_channel_id', 'assigned_user_id', 'sla_policy_id',
        'contact_phone', 'contact_name', 'last_message_preview', 'last_message_at',
        'window_24h_expires_at', 'unread_count', 'status', 'priority', 'lexo_rank',
        'first_inbound_at', 'first_response_at', 'first_response_time_seconds',
        'last_inbound_at', 'last_outbound_at', 'avg_response_time_seconds',
        'resolved_at', 'resolution_time_seconds', 'reopen_count',
        'messages_inbound_count', 'messages_outbound_count',
        'sla_first_response_breached', 'sla_resolution_breached', 'sla_status',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'window_24h_expires_at' => 'datetime',
        'first_inbound_at' => 'datetime',
        'first_response_at' => 'datetime',
        'last_inbound_at' => 'datetime',
        'last_outbound_at' => 'datetime',
        'resolved_at' => 'datetime',
        'unread_count' => 'integer',
        'first_response_time_seconds' => 'integer',
        'avg_response_time_seconds' => 'integer',
        'resolution_time_seconds' => 'integer',
        'reopen_count' => 'integer',
        'messages_inbound_count' => 'integer',
        'messages_outbound_count' => 'integer',
        'sla_first_response_breached' => 'boolean',
        'sla_resolution_breached' => 'boolean',
    ];

    protected $appends = ['window_24h_open', 'window_24h_seconds_remaining', 'window_24h_human_remaining'];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->uid = $m->uid ?: (string) Str::uuid());
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(WhatsappChannel::class, 'whatsapp_channel_id');
    }

    public function assignedAgent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function slaPolicy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsappMessage::class, 'whatsapp_conversation_id');
    }

    public function getWindow24hOpenAttribute(): bool
    {
        return $this->getWindow24hSecondsRemainingAttribute() > 0;
    }

    public function getWindow24hSecondsRemainingAttribute(): int
    {
        if ($this->window_24h_expires_at === null) {
            return 0;
        }
        $diff = (int) now('UTC')->diffInSeconds($this->window_24h_expires_at->copy()->utc(), false);
        return max(0, $diff);
    }

    public function getWindow24hHumanRemainingAttribute(): string
    {
        $sec = $this->getWindow24hSecondsRemainingAttribute();
        if ($sec <= 0) {
            return 'Cerrada';
        }
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        return $h > 0 ? "{$h}h {$m}m" : "{$m}m";
    }
}
