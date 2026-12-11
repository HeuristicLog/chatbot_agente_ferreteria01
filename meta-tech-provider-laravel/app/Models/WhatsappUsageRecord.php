<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappUsageRecord extends Model
{
    public const FREE_SERVICE_MONTHLY_LIMIT = 1000;

    // Tarifas oficiales Meta (Ecuador / Resto de LATAM, USD por mensaje entregado)
    public const RATES_USD = [
        'marketing' => 0.0740,
        'utility' => 0.0113,
        'authentication' => 0.0113,
        'service' => 0.0113, // Gratis hasta FREE_SERVICE_MONTHLY_LIMIT/mes
    ];

    protected $fillable = [
        'company_id',
        'whatsapp_channel_id',
        'billing_month',
        'direction',
        'category',
        'is_free',
        'estimated_cost_usd',
        'wamid',
    ];

    protected $casts = [
        'is_free' => 'boolean',
        'estimated_cost_usd' => 'float',
    ];

    /**
     * Registra un mensaje enviado o recibido y calcula automáticamente
     * si entra en cuota gratis o cuál es su costo estimado en USD.
     */
    public static function recordUsage(
        int $companyId,
        ?int $channelId,
        string $direction,
        string $category = 'service',
        ?string $wamid = null
    ): self {
        $month = now()->format('Y-m');
        $cat = strtolower($category);
        if (!isset(self::RATES_USD[$cat])) {
            $cat = 'service';
        }

        $isFree = false;
        $cost = 0.0;

        if ($direction === 'inbound') {
            // Todos los mensajes que envía el cliente a la empresa son siempre GRATIS
            $isFree = true;
            $cost = 0.0;
        } elseif ($cat === 'service') {
            $usedFree = self::where('company_id', $companyId)
                ->where('billing_month', $month)
                ->where('direction', 'outbound')
                ->where('category', 'service')
                ->where('is_free', true)
                ->count();

            if ($usedFree < self::FREE_SERVICE_MONTHLY_LIMIT) {
                $isFree = true;
                $cost = 0.0;
            } else {
                $cost = self::RATES_USD['service'];
            }
        } else {
            $cost = self::RATES_USD[$cat];
        }

        return self::create([
            'company_id' => $companyId,
            'whatsapp_channel_id' => $channelId,
            'billing_month' => $month,
            'direction' => $direction,
            'category' => $cat,
            'is_free' => $isFree,
            'estimated_cost_usd' => $cost,
            'wamid' => $wamid,
        ]);
    }
}
