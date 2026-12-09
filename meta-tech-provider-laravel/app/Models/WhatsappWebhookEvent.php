<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappWebhookEvent extends Model
{
    protected $table = 'whatsapp_webhook_events';

    protected $fillable = [
        'wamid',
        'waba_id',
        'phone_number_id',
        'field',
        'direction',
        'contact_phone',
        'message_body',
        'delivery_status',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'raw_payload' => 'array',
        ];
    }
}
