<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappChannel extends Model
{
    protected $table = 'whatsapp_channels';

    protected $fillable = [
        'waba_id',
        'phone_number_id',
        'display_phone',
        'business_name',
        'access_token',
        'connection_type',
        'status',
        'webhook_subscribed',
        'phone_registered',
    ];

    protected $hidden = [
        'access_token',
    ];

    /**
     * Cifrado automatico AES-256 en BD mediante APP_KEY de Laravel.
     */
    protected function casts(): array
    {
        return [
            'access_token'       => 'encrypted',
            'webhook_subscribed' => 'boolean',
            'phone_registered'   => 'boolean',
        ];
    }

    public function isCoexistence(): bool
    {
        return $this->connection_type === 'coexistence';
    }
}
