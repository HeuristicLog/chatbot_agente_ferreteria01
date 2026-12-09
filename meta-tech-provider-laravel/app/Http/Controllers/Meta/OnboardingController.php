<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappChannel;
use App\Services\MetaGraphService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class OnboardingController extends Controller
{
    public function __construct(private MetaGraphService $meta) {}

    /**
     * Recibe code, waba_id y phone_number_id desde Embedded Signup v4 (JS)
     * y ejecuta el flujo completo: OAuth -> Cifrar Token -> Suscribir WABA -> Registrar Numero.
     */
    public function complete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code'            => 'required|string',
            'waba_id'         => 'required|string|max:64',
            'phone_number_id' => 'required|string|max:64',
            'connection_type' => 'nullable|in:cloud_api,coexistence',
            'pin'             => 'nullable|digits:6',
        ]);

        try {
            // 1. Intercambiar code por access_token
            $oauth = $this->meta->exchangeCodeForToken($validated['code']);
            $accessToken = $oauth['access_token'] ?? null;
            if (!$accessToken) {
                return response()->json(['success' => false, 'message' => 'Meta no devolvio access_token.'], 422);
            }

            // 2. Guardar canal en BD con access_token cifrado automaticamente (cast 'encrypted')
            $channel = WhatsappChannel::updateOrCreate(
                ['phone_number_id' => $validated['phone_number_id']],
                [
                    'waba_id'         => $validated['waba_id'],
                    'access_token'    => $accessToken,
                    'connection_type' => $validated['connection_type'] ?? 'cloud_api',
                    'status'          => 'active',
                ]
            );

            // 3. Suscribir la WABA del cliente a tu App Tech Provider
            $subResult = $this->meta->subscribeAppToWaba($channel->waba_id, $accessToken);
            $channel->update(['webhook_subscribed' => true]);

            // 4. Registrar el numero en Cloud API (se omite si es 'coexistence')
            $regResult = $this->meta->registerPhoneNumber($channel, $validated['pin'] ?? null);
            if (empty($regResult['skipped'])) {
                $channel->update(['phone_registered' => true]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Canal conectado y activado correctamente.',
                'data'    => [
                    'channel_id'         => $channel->id,
                    'waba_id'            => $channel->waba_id,
                    'phone_number_id'    => $channel->phone_number_id,
                    'connection_type'    => $channel->connection_type,
                    'webhook_subscribed' => $channel->webhook_subscribed,
                    'phone_registered'   => $channel->phone_registered,
                    'meta_subscribe'     => $subResult,
                    'meta_register'      => $regResult,
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error durante el onboarding de Meta: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Lista los canales conectados (sin exponer access_token).
     */
    public function channels(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => WhatsappChannel::orderByDesc('updated_at')->get(),
        ]);
    }
}
