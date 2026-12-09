<?php

namespace App\Services;

use App\Models\WhatsappChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

class MetaGraphService
{
    private string $baseUrl;
    private string $version;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('meta.graph_base_url', 'https://graph.facebook.com'), '/');
        $this->version = (string) config('meta.graph_version', 'v22.0');
    }

    private function endpoint(string $path): string
    {
        return "{$this->baseUrl}/{$this->version}/" . ltrim($path, '/');
    }

    /**
     * Paso 1 Onboarding: Intercambia el 'code' de Embedded Signup v4 por access_token.
     */
    public function exchangeCodeForToken(string $code): array
    {
        $response = Http::timeout(15)->get($this->endpoint('oauth/access_token'), [
            'client_id'     => config('meta.app_id'),
            'client_secret' => config('meta.app_secret'),
            'code'          => $code,
        ]);

        if ($response->failed()) {
            throw new RuntimeException('Error OAuth Meta: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Paso 2 Onboarding: Suscribe la WABA del cliente a tu App Tech Provider.
     */
    public function subscribeAppToWaba(string $wabaId, string $accessToken): array
    {
        $response = Http::timeout(15)
            ->withToken($accessToken)
            ->post($this->endpoint("{$wabaId}/subscribed_apps"));

        if ($response->failed()) {
            throw new RuntimeException('Error suscribiendo WABA: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Paso 3 Onboarding: Registra el numero en Cloud API.
     * Si connection_type === 'coexistence', se omite este paso automaticamente.
     */
    public function registerPhoneNumber(WhatsappChannel $channel, ?string $pin = null): array
    {
        if ($channel->isCoexistence()) {
            return ['skipped' => true, 'reason' => 'Coexistence mode skips /register'];
        }

        $response = Http::timeout(15)
            ->withToken($channel->access_token)
            ->post($this->endpoint("{$channel->phone_number_id}/register"), [
                'messaging_product' => 'whatsapp',
                'pin'               => $pin ?? (string) config('meta.register_pin', '123456'),
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Error registrando numero en Cloud API: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Modulo App Review 1 (whatsapp_business_messaging):
     * Envia mensaje de texto aplicando Rate Limiting por tipo de conexion (20 mps en coexistencia).
     */
    public function sendTextMessage(WhatsappChannel $channel, string $toPhone, string $body): array
    {
        $limitPerSecond = $channel->isCoexistence()
            ? (int) config('meta.rate_limits.coexistence', 20)
            : (int) config('meta.rate_limits.cloud_api', 80);

        $rateKey = "meta_send:{$channel->phone_number_id}";
        if (RateLimiter::tooManyAttempts($rateKey, $limitPerSecond)) {
            throw new RuntimeException("Rate limit alcanzado ({$limitPerSecond} mps) para este canal.");
        }
        RateLimiter::hit($rateKey, 1);

        $cleanPhone = preg_replace('/\D+/', '', $toPhone);

        $response = Http::timeout(15)
            ->withToken($channel->access_token)
            ->post($this->endpoint("{$channel->phone_number_id}/messages"), [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $cleanPhone,
                'type'              => 'text',
                'text'              => ['body' => $body],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Error enviando mensaje WhatsApp: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Modulo App Review 2 (whatsapp_business_management):
     * Lista plantillas de mensajes de la WABA del cliente.
     */
    public function listTemplates(WhatsappChannel $channel, int $limit = 25): array
    {
        $response = Http::timeout(15)
            ->withToken($channel->access_token)
            ->get($this->endpoint("{$channel->waba_id}/message_templates"), [
                'limit' => $limit,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Error listando plantillas: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Modulo App Review 2 (whatsapp_business_management):
     * Crea una plantilla nueva en la WABA del cliente.
     */
    public function createTemplate(WhatsappChannel $channel, string $name, string $category, string $language, string $bodyText): array
    {
        $response = Http::timeout(15)
            ->withToken($channel->access_token)
            ->post($this->endpoint("{$channel->waba_id}/message_templates"), [
                'name'       => strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $name)),
                'category'   => strtoupper($category), // UTILITY | MARKETING | AUTHENTICATION
                'language'   => $language,             // es | en_US
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => $bodyText,
                    ],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Error creando plantilla: ' . $response->body());
        }

        return $response->json();
    }
}
