<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappUsageRecord;
use App\Services\CloudflareR2StorageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UsageController extends Controller
{
    public function __construct(private readonly CloudflareR2StorageService $r2)
    {
    }

    public function summary(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;
        $month = (string) $request->query('month', now()->format('Y-m'));

        $records = WhatsappUsageRecord::where('company_id', $companyId)
            ->where('billing_month', $month)
            ->get();

        $inboundCount = $records->where('direction', 'inbound')->count();
        $outboundRecords = $records->where('direction', 'outbound');
        $outboundTotal = $outboundRecords->count();

        $freeServiceUsed = $outboundRecords->where('category', 'service')->where('is_free', true)->count();
        $freeServiceLimit = WhatsappUsageRecord::FREE_SERVICE_MONTHLY_LIMIT;

        $byCategory = [];
        foreach (['service', 'utility', 'marketing', 'authentication'] as $cat) {
            $subset = $outboundRecords->where('category', $cat);
            $byCategory[$cat] = [
                'category' => strtoupper($cat),
                'count' => $subset->count(),
                'free_count' => $subset->where('is_free', true)->count(),
                'billable_count' => $subset->where('is_free', false)->count(),
                'unit_rate_usd' => WhatsappUsageRecord::RATES_USD[$cat],
                'estimated_cost_usd' => round((float) $subset->sum('estimated_cost_usd'), 4),
            ];
        }

        $totalCostUsd = round((float) $outboundRecords->sum('estimated_cost_usd'), 4);

        // Detectar si hubo error 131042 (problema de tarjeta/pago en Meta) en los últimos 7 días
        $billingAlert = WhatsappApiLog::where('company_id', $companyId)
            ->where('meta_raw_code', '131042')
            ->where('created_at', '>=', now()->subDays(7))
            ->exists();

        return ApiResponse::ok([
            'billing_month' => $month,
            'region' => 'Ecuador / Resto de Latinoamérica',
            'inbound_free_count' => $inboundCount,
            'outbound_total_count' => $outboundTotal,
            'free_service_used' => $freeServiceUsed,
            'free_service_limit' => $freeServiceLimit,
            'free_service_remaining' => max(0, $freeServiceLimit - $freeServiceUsed),
            'estimated_total_usd' => $totalCostUsd,
            'by_category' => array_values($byCategory),
            'billing_model' => [
                'type' => 'tech_provider_direct_meta',
                'card_alert_131042' => $billingAlert,
                'explanation' => 'Cada empresa registra su tarjeta directamente en Meta Business Manager; tu plataforma audita el consumo y costo estimado sin riesgo financiero.',
            ],
            'storage_r2' => $this->r2->statusSummary(),
        ], 'Métricas de consumo, cuota gratis y costos estimados cargadas.');
    }
}
