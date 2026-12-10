<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyMetaConfig extends Model
{
    protected $fillable = [
        'company_id',
        'app_id',
        'app_secret',
        'config_id',
        'webhook_verify_token',
        'graph_version',
        'default_connection_type',
        'http_timeout_seconds',
    ];

    /**
     * Encriptación AES-256-CBC + HMAC-SHA256 automática en reposo.
     */
    protected $casts = [
        'app_secret' => 'encrypted',
        'webhook_verify_token' => 'encrypted',
        'http_timeout_seconds' => 'integer',
    ];

    /**
     * Jamás exponer secretos en texto plano en respuestas JSON.
     */
    protected $hidden = [
        'app_secret',
        'webhook_verify_token',
    ];

    protected $appends = [
        'has_app_secret',
        'has_verify_token',
        'app_secret_masked',
        'verify_token_masked',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function getHasAppSecretAttribute(): bool
    {
        return !empty($this->attributes['app_secret']);
    }

    public function getHasVerifyTokenAttribute(): bool
    {
        return !empty($this->attributes['webhook_verify_token']);
    }

    public function getAppSecretMaskedAttribute(): ?string
    {
        $raw = $this->app_secret;
        if (!$raw) {
            return null;
        }
        return substr($raw, 0, 4) . str_repeat('•', max(6, strlen($raw) - 8)) . substr($raw, -4);
    }

    public function getVerifyTokenMaskedAttribute(): ?string
    {
        $raw = $this->webhook_verify_token;
        if (!$raw) {
            return null;
        }
        return substr($raw, 0, 4) . str_repeat('•', max(6, strlen($raw) - 8)) . substr($raw, -4);
    }
}
