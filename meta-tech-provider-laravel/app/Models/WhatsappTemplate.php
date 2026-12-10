<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappTemplate extends Model
{
    protected $fillable = [
        'company_id',
        'whatsapp_channel_id',
        'meta_template_id',
        'name',
        'category',
        'language',
        'components_json',
        'status',
        'rejection_reason',
        'last_synced_at',
    ];

    protected $casts = [
        'components_json' => 'array',
        'last_synced_at' => 'datetime',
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
