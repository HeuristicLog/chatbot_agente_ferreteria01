<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsappChannel extends Model
{
    protected $table = 'whatsapp_channels';

    protected $fillable = [
        'company_id',
        'waba_id',
        'phone_number_id',
        'display_phone',
        'business_name',
        'access_token',
        'connection_type',
        'mps_limit',
        'status',
        'webhook_subscribed',
        'phone_registered',
        'token_expires_at',
    ];

    /**
     * Token permanente/temporal SIEMPRE cifrado en PostgreSQL (AES-256-CBC + HMAC).
     */
    protected $casts = [
        'access_token' => 'encrypted',
        'webhook_subscribed' => 'boolean',
        'phone_registered' => 'boolean',
        'mps_limit' => 'integer',
        'token_expires_at' => 'datetime',
    ];

    protected $hidden = [
        'access_token',
    ];

    protected $appends = [
        'has_access_token',
        'token_masked',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(WhatsappTemplate::class);
    }

    public function isCoexistence(): bool
    {
        return $this->connection_type === 'coexistence';
    }

    public function effectiveMpsLimit(): int
    {
        return $this->isCoexistence() ? 20 : ($this->mps_limit ?: 80);
    }

    public function getHasAccessTokenAttribute(): bool
    {
        return !empty($this->attributes['access_token']);
    }

    public function getTokenMaskedAttribute(): ?string
    {
        $raw = $this->access_token;
        if (!$raw) {
            return null;
        }
        return substr($raw, 0, 8) . '••••••••' . substr($raw, -6);
    }
}
