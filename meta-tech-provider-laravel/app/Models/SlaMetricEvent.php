<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SlaMetricEvent extends Model
{
    protected $table = 'sla_metrics_events';
    public $timestamps = false;

    protected $fillable = [
        'uid', 'company_id', 'whatsapp_conversation_id', 'agent_user_id',
        'event_type', 'inbound_at', 'responded_at', 'response_seconds',
        'target_seconds', 'breached', 'occurred_date', 'occurred_hour', 'created_at',
    ];

    protected $casts = [
        'inbound_at' => 'datetime',
        'responded_at' => 'datetime',
        'created_at' => 'datetime',
        'response_seconds' => 'integer',
        'target_seconds' => 'integer',
        'breached' => 'boolean',
        'occurred_hour' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->uid = $m->uid ?: (string) Str::uuid());
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_user_id');
    }
}
