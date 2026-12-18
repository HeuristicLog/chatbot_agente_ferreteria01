<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappConversation;
use App\Services\OfferWindowGuardService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Endpoints de Optimización de Ofertas / Recomendaciones dentro de Ventana Segura 23h 50m (Cost-Guard).
 */
class OfferController extends Controller
{
    public function __construct(private readonly OfferWindowGuardService $guard)
    {
    }

    /**
     * Lista conversaciones elegibles con ventana segura 23h 50m abierta y calcula ahorro total vs frío ($0.0740/msg).
     */
    public function eligible(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;
        $convs = WhatsappConversation::where('company_id', $companyId)
            ->orderByDesc('window_24h_expires_at')
            ->limit(100)
            ->get();

        $eligible = [];
        $blocked = 0;
        $totalSavings = 0.0;

        foreach ($convs as $c) {
            $ev = $this->guard->evaluateWindow($c);
            if ($ev['safe_window_open']) {
                $eligible[] = array_merge($ev, ['contact_name' => $c->contact_name]);
                $totalSavings += $ev['savings_usd'];
            } else {
                $blocked++;
            }
        }

        return ApiResponse::ok([
            'eligible_count' => count($eligible),
            'blocked_closed_count' => $blocked,
            'safety_buffer_minutes' => (int) (OfferWindowGuardService::SAFETY_BUFFER_SECONDS / 60),
            'potential_savings_usd' => round($totalSavings, 4),
            'conversations' => $eligible,
        ], 'Evaluación de ventana segura 23h 50m completada.');
    }

    public function check(Request $request, int $conversationId): JsonResponse
    {
        $conv = WhatsappConversation::where('company_id', $request->user()->company_id)->find($conversationId);
        if (!$conv) {
            return ApiResponse::error('CONVERSATION_NOT_FOUND', 'validation', 'Conversación no encontrada.', 404);
        }

        return ApiResponse::ok($this->guard->evaluateWindow($conv), 'Estado exacto de ventana segura evaluado en UTC.');
    }

    public function send(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'conversation_id' => ['required', 'integer'],
            'body' => ['required', 'string', 'max:1024'],
            'cta_url' => ['nullable', 'url', 'max:500'],
            'cta_label' => ['nullable', 'string', 'max:20'],
            'allow_paid_marketing_fallback' => ['sometimes', 'boolean'],
            'marketing_template_name' => ['nullable', 'string', 'max:128'],
            'language' => ['nullable', 'string', 'max:16'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los parámetros de envío de oferta.', 422, null, null, null, $validator->errors());
        }

        $user = $request->user();
        $conv = WhatsappConversation::with(['channel', 'company.metaConfig'])
            ->where('company_id', $user->company_id)
            ->find($request->integer('conversation_id'));

        if (!$conv) {
            return ApiResponse::error('CONVERSATION_NOT_FOUND', 'validation', 'Conversación no encontrada.', 404);
        }

        $result = $this->guard->sendOptimizedOffer(
            $conv,
            $user,
            trim((string) $request->input('body')),
            $request->input('cta_url'),
            $request->input('cta_label'),
            $request->boolean('allow_paid_marketing_fallback', false),
            $request->input('marketing_template_name'),
            (string) $request->input('language', 'es'),
            $request->boolean('dry_run', false),
            $request
        );

        return ApiResponse::fromWrapperResult($result);
    }
}
