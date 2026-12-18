<?php

namespace App\Services;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappUsageRecord;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Motor Cost-Guard de Ventana Segura 23h 50m (Sincronizado con el timestamp UTC oficial de Meta).
 * - Usa el timestamp Unix UTC de Meta (`messages[].timestamp`) en lugar del reloj local.
 * - Aplica un margen de seguridad (Safety Buffer) de 10 minutos (85,800s en vez de 86,400s).
 * - Dentro de la ventana segura: envía ofertas como mensaje libre/interactivo ($0 gratis o $0.0113),
 *   NUNCA como plantilla Marketing ($0.0740).
 * - Fuera de la ventana segura: BLOQUEA por defecto (`WINDOW_CLOSED_COST_GUARD`) para evitar cobros
 *   accidentales de $0.0740 USD, salvo autorización explícita (`allow_paid_marketing_fallback = true`).
 */
class OfferWindowGuardService
{
    public const HARD_WINDOW_SECONDS = 86400;     // 24h 00m exactas de Meta
    public const SAFETY_BUFFER_SECONDS = 600;     // 10 min de margen de seguridad
    public const SAFE_WINDOW_SECONDS = 85800;     // 23h 50m ventana segura operativa

    public function __construct(private readonly MetaApiWrapper $meta)
    {
    }

    /**
     * Calcula la expiración segura en UTC a partir del timestamp oficial de Meta.
     */
    public static function safeExpiryFromMetaTimestamp(?int $metaUnixTimestamp): Carbon
    {
        $baseUtc = ($metaUnixTimestamp && $metaUnixTimestamp > 1000000000)
            ? Carbon::createFromTimestampUTC($metaUnixTimestamp)
            : Carbon::now('UTC');

        return $baseUtc->copy()->addSeconds(self::SAFE_WINDOW_SECONDS);
    }

    /**
     * Evalúa al segundo el estado real de la ventana 23h 50m y el costo estimado exacto.
     */
    public function evaluateWindow(WhatsappConversation $conv): array
    {
        $nowUtc = Carbon::now('UTC');
        $expiryUtc = $conv->window_24h_expires_at
            ? $conv->window_24h_expires_at->copy()->utc()
            : ($conv->last_inbound_at ? $conv->last_inbound_at->copy()->utc()->addSeconds(self::SAFE_WINDOW_SECONDS) : null);

        $secondsRemaining = $expiryUtc ? (int) $nowUtc->diffInSeconds($expiryUtc, false) : -1;
        $isSafeOpen = $secondsRemaining > 0;

        // Verificar si aún tiene cuota gratis de servicio (1,000/mes)
        $month = $nowUtc->format('Y-m');
        $usedFree = WhatsappUsageRecord::where('company_id', $conv->company_id)
            ->where('billing_month', $month)
            ->where('direction', 'outbound')
            ->where('category', 'service')
            ->where('is_free', true)
            ->count();

        $hasFreeQuota = $usedFree < WhatsappUsageRecord::FREE_SERVICE_MONTHLY_LIMIT;
        $marketingRate = WhatsappUsageRecord::RATES_USD['marketing']; // 0.0740
        $serviceRate = $hasFreeQuota ? 0.0 : WhatsappUsageRecord::RATES_USD['service']; // 0.0000 o 0.0113

        $estimatedCost = $isSafeOpen ? $serviceRate : $marketingRate;
        $savingsVsCold = round(max(0, $marketingRate - $estimatedCost), 4);

        return [
            'conversation_id' => $conv->id,
            'contact_phone' => $conv->contact_phone,
            'server_utc_now' => $nowUtc->toIso8601String(),
            'last_inbound_utc' => $conv->last_inbound_at?->copy()->utc()->toIso8601String(),
            'safe_window_expires_utc' => $expiryUtc?->toIso8601String(),
            'safety_buffer_minutes' => (int) (self::SAFETY_BUFFER_SECONDS / 60),
            'seconds_remaining' => max(0, $secondsRemaining),
            'human_remaining' => self::formatSeconds(max(0, $secondsRemaining)),
            'safe_window_open' => $isSafeOpen,
            'recommended_mode' => $isSafeOpen ? 'service_session_message' : 'blocked_requires_marketing_template',
            'estimated_cost_usd' => $estimatedCost,
            'cold_marketing_cost_usd' => $marketingRate,
            'savings_usd' => $savingsVsCold,
            'free_service_remaining' => max(0, WhatsappUsageRecord::FREE_SERVICE_MONTHLY_LIMIT - $usedFree),
        ];
    }

    /**
     * Envía una oferta/recomendación con protección estricta Cost-Guard.
     */
    public function sendOptimizedOffer(
        WhatsappConversation $conv,
        User $user,
        string $offerBody,
        ?string $ctaUrl = null,
        ?string $ctaLabel = null,
        bool $allowPaidMarketingFallback = false,
        ?string $marketingTemplateName = null,
        string $language = 'es',
        bool $dryRun = false,
        ?Request $request = null
    ): array {
        $eval = $this->evaluateWindow($conv);
        $channel = $conv->channel;

        if (!$channel) {
            return [
                'success' => false,
                'http_code' => 404,
                'error_code' => 'CHANNEL_NOT_FOUND',
                'source' => 'validation',
                'message' => 'La conversación no tiene un canal de WhatsApp activo.',
            ];
        }

        // CASO 1: Ventana segura 23h 50m CERRADA -> Cost-Guard bloquea cobro accidental de $0.0740
        if (!$eval['safe_window_open'] && !$allowPaidMarketingFallback) {
            AuditService::record(
                $conv->company_id,
                $user->id,
                'offer.blocked_cost_guard',
                'conversation',
                $conv->id,
                null,
                ['saved_usd' => $eval['cold_marketing_cost_usd'], 'reason' => 'window_23h50m_closed'],
                $request
            );

            return [
                'success' => false,
                'http_code' => 409,
                'error_code' => 'WINDOW_CLOSED_COST_GUARD',
                'source' => 'cost_guard',
                'message' => 'Envío bloqueado por Cost-Guard: la ventana segura de 23h 50m cerró. Se evitó un cobro accidental de $0.0740 USD por plantilla Marketing.',
                'action_hint' => 'Espera a que el cliente vuelva a escribir o habilita explícitamente allow_paid_marketing_fallback=true si apruebas pagar $0.0740 USD.',
                'data' => $eval,
            ];
        }

        if ($dryRun) {
            return [
                'success' => true,
                'http_code' => 200,
                'message' => $eval['safe_window_open']
                    ? "Simulación aprobada (Modo Ahorro): se enviaría como mensaje de sesión (costo estimado: \${$eval['estimated_cost_usd']} USD, ahorro: \${$eval['savings_usd']} USD)."
                    : "Simulación con fallback autorizado: se enviaría plantilla Marketing (costo estimado: \$0.0740 USD).",
                'data' => array_merge($eval, ['dry_run' => true]),
            ];
        }

        // CASO 2: Ventana segura ABIERTA -> enviar como mensaje libre o interactivo CTA URL ($0 o $0.0113, NUNCA plantilla Marketing)
        if ($eval['safe_window_open']) {
            if ($ctaUrl) {
                $res = $this->meta->request(
                    'POST',
                    "{$channel->phone_number_id}/messages",
                    'send_optimized_offer_cta',
                    $channel->access_token,
                    [
                        'messaging_product' => 'whatsapp',
                        'recipient_type' => 'individual',
                        'to' => preg_replace('/\D+/', '', $conv->contact_phone),
                        'type' => 'interactive',
                        'interactive' => [
                            'type' => 'cta_url',
                            'body' => ['text' => $offerBody],
                            'action' => [
                                'name' => 'cta_url',
                                'parameters' => [
                                    'display_text' => mb_substr($ctaLabel ?: 'Ver Oferta', 0, 20),
                                    'url' => $ctaUrl,
                                ],
                            ],
                        ],
                    ],
                    $conv->company?->metaConfig,
                    $conv->company_id,
                    $channel->id
                );
            } else {
                $res = $this->meta->sendText($channel, $conv->contact_phone, $offerBody, $conv->company?->metaConfig);
            }

            // Doble seguro: si Meta devuelve 131047 (ventana recién cerrada), marcar cerrada y NO cobrar ni reintentar con Marketing
            if (!$res['success'] && ($res['meta_raw_code'] ?? null) === '131047') {
                $conv->update(['window_24h_expires_at' => Carbon::now('UTC')->subSecond()]);
                return [
                    'success' => false,
                    'http_code' => 409,
                    'error_code' => 'WINDOW_CLOSED_BY_META_131047',
                    'source' => 'meta',
                    'message' => 'Meta indicó que la ventana de 24h cerró (Error 131047). No se realizó ningún cobro y Cost-Guard evitó reintentar con plantilla de $0.0740 USD.',
                    'action_hint' => 'Ventana sincronizada como cerrada en base de datos.',
                    'meta_raw_code' => '131047',
                    'duration_ms' => $res['duration_ms'] ?? null,
                ];
            }

            if ($res['success']) {
                $wamid = $res['data']['messages'][0]['id'] ?? null;
                WhatsappMessage::create([
                    'company_id' => $conv->company_id,
                    'whatsapp_conversation_id' => $conv->id,
                    'sender_user_id' => $user->id,
                    'wamid' => $wamid,
                    'direction' => 'outbound',
                    'is_private_note' => false,
                    'type' => 'text',
                    'body' => "[Oferta 24h Ahorro] {$offerBody}",
                    'delivery_status' => 'sent',
                    'sent_at' => now(),
                ]);
                WhatsappUsageRecord::recordUsage($conv->company_id, $channel->id, 'outbound', 'service', $wamid);
                AuditService::record($conv->company_id, $user->id, 'offer.sent_optimized', 'conversation', $conv->id, null, ['cost_usd' => $eval['estimated_cost_usd'], 'saved_usd' => $eval['savings_usd']], $request);

                return [
                    'success' => true,
                    'http_code' => 200,
                    'duration_ms' => $res['duration_ms'] ?? null,
                    'message' => "Oferta enviada dentro de la ventana segura 23h 50m (costo: \${$eval['estimated_cost_usd']} USD · ahorro: \${$eval['savings_usd']} USD).",
                    'data' => array_merge($eval, ['meta' => $res['data']]),
                ];
            }

            return $res;
        }

        // CASO 3: Fallback autorizado explícitamente a plantilla Marketing ($0.0740)
        if (!$marketingTemplateName) {
            return [
                'success' => false,
                'http_code' => 422,
                'error_code' => 'MARKETING_TEMPLATE_REQUIRED',
                'source' => 'validation',
                'message' => 'Para enviar fuera de ventana con fallback autorizado debes indicar marketing_template_name.',
            ];
        }

        $res = $this->meta->sendTemplate($channel, $conv->contact_phone, $marketingTemplateName, $language, [], $conv->company?->metaConfig);
        if ($res['success']) {
            $wamid = $res['data']['messages'][0]['id'] ?? null;
            WhatsappUsageRecord::recordUsage($conv->company_id, $channel->id, 'outbound', 'marketing', $wamid);
            AuditService::record($conv->company_id, $user->id, 'offer.sent_paid_marketing', 'conversation', $conv->id, null, ['template' => $marketingTemplateName, 'cost_usd' => 0.0740], $request);
        }

        return $res;
    }

    public static function formatSeconds(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'Cerrada';
        }
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        return $h > 0 ? "{$h}h {$m}m" : "{$m}m";
    }
}
