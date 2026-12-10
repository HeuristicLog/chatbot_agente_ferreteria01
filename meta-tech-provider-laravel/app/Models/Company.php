<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Company extends Model
{
    protected $fillable = [
        'name',
        'ruc_tax_id',
        'domain',
        'privacy_url',
        'terms_url',
        'ssl_status',
        'ssl_expires_at',
        'business_verified',
        'active',
    ];

    protected $casts = [
        'ssl_expires_at' => 'datetime',
        'business_verified' => 'boolean',
        'active' => 'boolean',
    ];

    public function metaConfig(): HasOne
    {
        return $this->hasOne(CompanyMetaConfig::class);
    }

    public function channels(): HasMany
    {
        return $this->hasMany(WhatsappChannel::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(WhatsappTemplate::class);
    }

    public function apiLogs(): HasMany
    {
        return $this->hasMany(WhatsappApiLog::class);
    }
}
