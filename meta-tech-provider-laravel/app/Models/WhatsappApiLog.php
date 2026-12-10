<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappApiLog extends Model
{
    protected $fillable = [
        'company_id',
        'whatsapp_channel_id',
        'action',
        'endpoint',
        'http_status',
        'success',
        'error_code',
        'error_source',
        'meta_raw_code',
        'message',
        'duration_ms',
        'payload_summary',
    ];

    protected $casts = [
        'success' => 'boolean',
        'http_status' => 'integer',
        'duration_ms' => 'integer',
        'payload_summary' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(WhatsappChannel::class, 'whatsapp_channel_id');
    }
}
