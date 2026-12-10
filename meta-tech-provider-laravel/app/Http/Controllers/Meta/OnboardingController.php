<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappChannel;
use App\Services\MetaApiWrapper;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class OnboardingController extends Controller
{
    public function __construct(private readonly MetaApiWrapper $meta)
    {
    }

    public function channels(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;
        $channels = WhatsappChannel::where('company_id', $companyId)
            ->orderByDesc('updated_at')
            ->get();

        return ApiResponse::ok($channels, 'Canales de WhatsApp cargados.');
    }

    /**
     * Completa el Embedded Signup v4 (Cloud API o Coexistencia).
     * - Cloud API: intercambia code -> guarda token cifrado -> suscribe WABA -> registra número (/register) -> 80 mps.
     * - Coexistencia: intercambia code -> guarda token cifrado -> suscribe WABA -> OMITE /register -> 20 mps.
     */
    public function completeEmbeddedSignup(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'min:10'],
            'waba_id' => ['required', 'string', 'max:64'],
            'phone_number_id' => ['required', 'string', 'max:64'],
            'business_name' => ['nullable', 'string', 'max:160'],
            'connection_type' => ['required', 'in:cloud_api,coexistence'],
            'pin' => ['nullable', 'digits:6'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Datos incompletos de Embedded Signup v4.', 422, null, null, null, $validator->errors());
        }

        $company = $request->user()->company;
        $config = $company?->metaConfig;

        if (!$config || !$config->app_id || !$config->app_secret) {
            return ApiResponse::error(
                'META_CONFIG_INCOMPLETE',
                'validation',
                'Configura primero App ID y App Secret en la pestaña Configuración de Empresa.',
                422,
                'Ve a Configuración -> Credenciales Meta y guarda tus llaves cifradas.'
            );
        }

        // Paso 1: Intercambiar code por access_token
        $tokenRes = $this->meta->exchangeOAuthCode($config, $request->input('code'));
        if (!$tokenRes['success']) {
            return ApiResponse::fromWrapperResult($tokenRes);
        }

        $accessToken = $tokenRes['data']['access_token'] ?? null;
        if (!$accessToken) {
            return ApiResponse::error('META_TOKEN_MISSING', 'meta', 'Meta no devolvió un access_token en el intercambio OAuth.', 502);
        }

        $mode = $request->input('connection_type');
        $channel = WhatsappChannel::updateOrCreate(
            ['phone_number_id' => $request->input('phone_number_id')],
            [
                'company_id' => $company->id,
                'waba_id' => $request->input('waba_id'),
                'business_name' => $request->input('business_name') ?: $company->name,
                'access_token' => $accessToken,
                'connection_type' => $mode,
                'mps_limit' => $mode === 'coexistence' ? 20 : 80,
                'status' => 'active',
            ]
        );

        // Paso 2: Suscribir WABA al Webhook global
        $subRes = $this->meta->subscribeWaba($channel, $config);
        $channel->webhook_subscribed = (bool) ($subRes['success'] ?? false);

        // Paso 3: Registrar número (automáticamente omitido si es Coexistencia)
        $regRes = $this->meta->registerPhone($channel, $request->input('pin', '123456'), $config);
        $channel->phone_registered = $channel->isCoexistence() ? true : (bool) ($regRes['success'] ?? false);
        $channel->save();

        return ApiResponse::ok([
            'channel' => $channel->fresh(),
            'steps' => [
                'oauth_exchange' => true,
                'waba_subscribed' => $channel->webhook_subscribed,
                'phone_registered' => $channel->phone_registered,
                'coexistence_register_skipped' => $channel->isCoexistence(),
            ],
        ], $channel->isCoexistence()
            ? 'Canal conectado en modo COEXISTENCIA (App móvil + API, tope 20 mps).'
            : 'Canal conectado en modo CLOUD API (hasta 80-1000 mps).');
    }

    /**
     * Alta o actualización manual de un canal desde el Frontend (útil para pruebas / App Review).
     */
    public function upsertManualChannel(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'waba_id' => ['required', 'string', 'max:64'],
            'phone_number_id' => ['required', 'string', 'max:64'],
            'display_phone' => ['nullable', 'string', 'max:32'],
            'business_name' => ['required', 'string', 'max:160'],
            'access_token' => ['nullable', 'string', 'min:20'],
            'connection_type' => ['required', 'in:cloud_api,coexistence'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los datos del canal de WhatsApp.', 422, null, null, null, $validator->errors());
        }

        $company = $request->user()->company;
        $existing = WhatsappChannel::where('phone_number_id', $request->input('phone_number_id'))->first();

        if (!$existing && !$request->filled('access_token')) {
            return ApiResponse::error('TOKEN_REQUIRED', 'validation', 'Debes ingresar el Access Token para registrar un canal nuevo.', 422);
        }

        $mode = $request->input('connection_type');
        $data = [
            'company_id' => $company->id,
            'waba_id' => trim($request->input('waba_id')),
            'display_phone' => $request->input('display_phone'),
            'business_name' => $request->input('business_name'),
            'connection_type' => $mode,
            'mps_limit' => $mode === 'coexistence' ? 20 : 80,
            'status' => 'active',
        ];

        if ($request->filled('access_token')) {
            $data['access_token'] = trim($request->input('access_token'));
        }

        $channel = WhatsappChannel::updateOrCreate(
            ['phone_number_id' => trim($request->input('phone_number_id'))],
            $data
        );

        return ApiResponse::ok($channel->fresh(), 'Canal guardado con token cifrado (AES-256).');
    }
}
