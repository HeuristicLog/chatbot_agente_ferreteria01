<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappMessage extends Model
{
    protected $fillable = [
        'company_id',
        'whatsapp_conversation_id',
        'wamid',
        'direction',
        'type',
        'body',
        'template_name',
        'media_r2_key',
        'media_mime',
        'media_size_bytes',
        'delivery_status',
        'error_code',
    ];

    protected $casts = [
        'media_size_bytes' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversation::class, 'whatsapp_conversation_id');
    }
}
