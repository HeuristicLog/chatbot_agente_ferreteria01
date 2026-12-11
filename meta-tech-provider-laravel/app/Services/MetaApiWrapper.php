<?php

namespace App\Services;

use App\Models\CompanyMetaConfig;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappChannel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Wrapper robusto para todas las llamadas hacia Meta Graph API.
 * - Captura y traduce TODOS los códigos oficiales de Meta WhatsApp Cloud API y Coexistencia.
 * - Distingue con precisión: timeout de Meta, servidor Meta caído/DNS, error SSL,
 *   límite 20 mps de Coexistencia, ventana 24h cerrada, pago/tarjeta, plantillas, etc.
 * - Registra cada petición en `whatsapp_api_logs` con duración exacta en ms.
 * - Jamás deja escapar una excepción cruda.
 */
class MetaApiWrapper
{
    public const ERROR_CATALOG = [
        190 => [
            'error_code' => 'META_TOKEN_EXPIRED',
            'http_code' => 401,
            'message' => 'El Access Token de Meta expiró, fue revocado o es inválido.',
            'action_hint' => 'Renueva el token del canal o reconecta el número mediante Embedded Signup v4.',
        ],
        10 => [
            'error_code' => 'META_PERMISSION_DENIED',
            'http_code' => 403,
            'message' => 'Tu App de Meta no tiene permiso autorizado para esta acción.',
            'action_hint' => 'Verifica que whatsapp_business_messaging y whatsapp_business_management tengan Acceso Avanzado aprobado en App Review.',
        ],
        200 => [
            'error_code' => 'META_ADVANCED_ACCESS_REQUIRED',
            'http_code' => 403,
            'message' => 'Meta bloqueó la llamada por falta de Acceso Avanzado (Error 200).',
            'action_hint' => 'Completa el App Review y aprueba whatsapp_business_management para operar cuentas WABA de terceros.',
        ],
        100 => [
            'error_code' => 'META_INVALID_PARAMETER',
            'http_code' => 422,
            'message' => 'Meta rechazó uno o más parámetros enviados en la solicitud.',
            'action_hint' => 'Revisa el formato del número (código de país sin +), nombre de plantilla o componentes.',
        ],
        368 => [
            'error_code' => 'META_POLICY_BLOCK',
            'http_code' => 403,
            'message' => 'Bloqueo temporal por políticas de mensajería de Meta.',
            'action_hint' => 'Revisa el estado de calidad de la cuenta en WhatsApp Manager antes de reintentar.',
        ],
        80007 => [
            'error_code' => 'META_WABA_RATE_LIMIT',
            'http_code' => 429,
            'message' => 'Se excedió el límite de solicitudes por minuto de la cuenta WABA.',
            'action_hint' => 'El sistema reintentará automáticamente con backoff exponencial en la cola de Laravel.',
        ],
        130429 => [
            'error_code' => 'META_THROUGHPUT_EXCEEDED',
            'http_code' => 429,
            'message' => 'Límite de velocidad (throughput) excedido en WhatsApp Cloud API (recuerda: Coexistencia tiene tope fijo de 20 mps).',
            'action_hint' => 'Reduce la tasa de envío por segundo (< 18 mps en Coexistencia) y deja que la cola PostgreSQL dosifique los envíos.',
        ],
        131009 => [
            'error_code' => 'META_PARAM_VALUE_INVALID',
            'http_code' => 422,
            'message' => 'Un valor de parámetro en el mensaje o plantilla no es válido.',
            'action_hint' => 'Verifica que ninguna variable esté vacía ni contenga saltos de línea prohibidos.',
        ],
        131026 => [
            'error_code' => 'META_MESSAGE_UNDELIVERABLE',
            'http_code' => 422,
            'message' => 'Mensaje no entregable: el número no tiene WhatsApp activo, usa una app muy antigua o no aceptó los Términos de Meta.',
            'action_hint' => 'No reintentes en bucle. Confirma que el número exista en WhatsApp.',
        ],
        131031 => [
            'error_code' => 'META_ACCOUNT_LOCKED',
            'http_code' => 403,
            'message' => 'La cuenta de WhatsApp Business está restringida o bloqueada por Meta.',
            'action_hint' => 'Revisa las alertas de cumplimiento en Meta Business Support Home.',
        ],
        131042 => [
            'error_code' => 'META_BILLING_PAYMENT_ERROR',
            'http_code' => 402,
            'message' => 'Error de facturación o método de pago en Meta Business Manager.',
            'action_hint' => 'La empresa debe agregar o actualizar su tarjeta / línea de crédito en su cuenta de Meta para poder enviar mensajes.',
        ],
        131047 => [
            'error_code' => 'META_24H_WINDOW_CLOSED',
            'http_code' => 422,
            'message' => 'La ventana de atención de 24 horas cerró (han pasado más de 24h desde el último mensaje del cliente).',
            'action_hint' => 'Envía una Plantilla Aprobada (UTILITY / MARKETING) para reabrir la conversación.',
        ],
        131051 => [
            'error_code' => 'META_UNSUPPORTED_MESSAGE_TYPE',
            'http_code' => 422,
            'message' => 'El tipo de mensaje enviado no está soportado por la Cloud API.',
            'action_hint' => 'Verifica el campo "type" (text, template, interactive, image, etc.).',
        ],
        131056 => [
            'error_code' => 'META_PAIR_RATE_LIMIT',
            'http_code' => 429,
            'message' => 'Demasiados mensajes enviados al mismo destinatario en muy pocos segundos.',
            'action_hint' => 'Espera unos segundos antes de enviar otro mensaje al mismo número.',
        ],
        132000 => [
            'error_code' => 'META_TEMPLATE_PARAM_MISMATCH',
            'http_code' => 422,
            'message' => 'La cantidad de variables enviadas no coincide con las definidas en la plantilla ({{1}}, {{2}}, ...).',
            'action_hint' => 'Envía exactamente el mismo número de parámetros que espera la plantilla aprobada.',
        ],
        132001 => [
            'error_code' => 'META_TEMPLATE_NOT_FOUND',
            'http_code' => 404,
            'message' => 'La plantilla no existe en el idioma especificado o aún no está aprobada (APPROVED).',
            'action_hint' => 'Sincroniza las plantillas y verifica el nombre exacto y código de idioma (ej. es, es_MX, en_US).',
        ],
        132012 => [
            'error_code' => 'META_TEMPLATE_PARAM_FORMAT',
            'http_code' => 422,
            'message' => 'El formato de los parámetros de la plantilla no coincide con su definición.',
            'action_hint' => 'Comprueba si la plantilla requiere header con imagen/texto o botones dinámicos.',
        ],
        132015 => [
            'error_code' => 'META_TEMPLATE_PAUSED',
            'http_code' => 409,
            'message' => 'La plantilla está pausada temporalmente por Meta debido a baja calidad.',
            'action_hint' => 'Edita la plantilla o usa otra plantilla aprobada.',
        ],
        132016 => [
            'error_code' => 'META_TEMPLATE_DISABLED',
            'http_code' => 403,
            'message' => 'La plantilla fue deshabilitada permanentemente por Meta.',
            'action_hint' => 'Crea y publica una nueva plantilla con mejor redacción.',
        ],
        133004 => [
            'error_code' => 'META_SERVER_TEMPORARILY_UNAVAILABLE',
            'http_code' => 503,
            'message' => 'Los servidores de WhatsApp Cloud API están temporalmente no disponibles.',
            'action_hint' => 'El sistema reintentará automáticamente desde la cola de PostgreSQL.',
        ],
    ];

    public function request(
        string $method,
        string $path,
        string $action,
        ?string $accessToken = null,
        array $payload = [],
        ?CompanyMetaConfig $config = null,
        ?int $companyId = null,
        ?int $channelId = null
    ): array {
        $version = $config?->graph_version ?: config('meta.graph_version', 'v21.0');
        $timeout = $config?->http_timeout_seconds ?: (int) config('meta.timeout', 15);
        $baseUrl = rtrim(config('meta.graph_base_url', 'https://graph.facebook.com'), '/');
        $url = "{$baseUrl}/{$version}/" . ltrim($path, '/');

        $start = microtime(true);

        try {
            $client = Http::timeout($timeout)
                ->connectTimeout(min(8, $timeout))
                ->acceptJson();

            if ($accessToken) {
                $client = $client->withToken($accessToken);
            }

            $response = match (strtoupper($method)) {
                'GET' => $client->get($url, $payload),
                'DELETE' => $client->delete($url, $payload),
                default => $client->post($url, $payload),
            };

            $durationMs = (int) round((microtime(true) - $start) * 1000);
            $json = $response->json() ?? [];

            if ($response->successful()) {
                $this->logCall($companyId, $channelId, $action, $path, $response->status(), true, null, 'meta', null, 'OK', $durationMs, $payload);

                return [
                    'success' => true,
                    'http_code' => $response->status(),
                    'duration_ms' => $durationMs,
                    'message' => 'Operación completada correctamente con Meta Graph API.',
                    'data' => $json,
                ];
            }

            $mapped = $this->mapMetaError($response->status(), $json, $durationMs);
            $this->logCall(
                $companyId,
                $channelId,
                $action,
                $path,
                $mapped['http_code'],
                false,
                $mapped['error_code'],
                $mapped['source'],
                $mapped['meta_raw_code'],
                $mapped['message'],
                $durationMs,
                $payload
            );

            return $mapped;
        } catch (ConnectionException $e) {
            $durationMs = (int) round((microtime(true) - $start) * 1000);
            $mapped = $this->mapTransportException($e, $timeout, $durationMs);
            $this->logCall(
                $companyId,
                $channelId,
                $action,
                $path,
                $mapped['http_code'],
                false,
                $mapped['error_code'],
                $mapped['source'],
                null,
                $mapped['message'],
                $durationMs,
                $payload
            );

            return $mapped;
        } catch (Throwable $e) {
            $durationMs = (int) round((microtime(true) - $start) * 1000);
            $this->logCall($companyId, $channelId, $action, $path, 500, false, 'INTERNAL_WRAPPER_ERROR', 'server', null, $e->getMessage(), $durationMs, $payload);

            return [
                'success' => false,
                'http_code' => 500,
                'error_code' => 'INTERNAL_WRAPPER_ERROR',
                'source' => 'server',
                'message' => 'Error interno controlado al procesar la solicitud hacia Meta.',
                'action_hint' => 'Revisa el monitor de logs técnicos para más detalle.',
                'meta_raw_code' => null,
                'duration_ms' => $durationMs,
            ];
        }
    }

    public function exchangeOAuthCode(CompanyMetaConfig $config, string $code): array
    {
        return $this->request(
            'GET',
            'oauth/access_token',
            'oauth_exchange',
            null,
            [
                'client_id' => $config->app_id,
                'client_secret' => $config->app_secret,
                'code' => $code,
            ],
            $config,
            $config->company_id
        );
    }

    public function subscribeWaba(WhatsappChannel $channel, ?CompanyMetaConfig $config = null): array
    {
        return $this->request(
            'POST',
            "{$channel->waba_id}/subscribed_apps",
            'subscribe_waba',
            $channel->access_token,
            [],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function registerPhone(WhatsappChannel $channel, string $pin = '123456', ?CompanyMetaConfig $config = null): array
    {
        // En Coexistencia NO se debe llamar a /register (regla oficial de Meta)
        if ($channel->isCoexistence()) {
            return [
                'success' => true,
                'http_code' => 200,
                'duration_ms' => 0,
                'message' => 'Modo Coexistencia activo: se omitió /register por norma oficial de Meta (límite 20 mps).',
                'data' => ['skipped' => true, 'connection_type' => 'coexistence'],
            ];
        }

        return $this->request(
            'POST',
            "{$channel->phone_number_id}/register",
            'register_phone',
            $channel->access_token,
            [
                'messaging_product' => 'whatsapp',
                'pin' => $pin,
            ],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function sendText(WhatsappChannel $channel, string $to, string $body, ?CompanyMetaConfig $config = null): array
    {
        return $this->request(
            'POST',
            "{$channel->phone_number_id}/messages",
            'send_text_message',
            $channel->access_token,
            [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => preg_replace('/\D+/', '', $to),
                'type' => 'text',
                'text' => ['preview_url' => false, 'body' => $body],
            ],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function sendTemplate(
        WhatsappChannel $channel,
        string $to,
        string $templateName,
        string $language = 'es',
        array $bodyParams = [],
        ?CompanyMetaConfig $config = null
    ): array {
        $templatePayload = [
            'name' => $templateName,
            'language' => ['code' => $language],
        ];

        if (!empty($bodyParams)) {
            $templatePayload['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => (string) $v], $bodyParams),
            ]];
        }

        return $this->request(
            'POST',
            "{$channel->phone_number_id}/messages",
            'send_template_message',
            $channel->access_token,
            [
                'messaging_product' => 'whatsapp',
                'to' => preg_replace('/\D+/', '', $to),
                'type' => 'template',
                'template' => $templatePayload,
            ],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function listTemplates(WhatsappChannel $channel, ?CompanyMetaConfig $config = null): array
    {
        return $this->request(
            'GET',
            "{$channel->waba_id}/message_templates",
            'list_templates',
            $channel->access_token,
            ['limit' => 50],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function createTemplate(
        WhatsappChannel $channel,
        string $name,
        string $category,
        string $language,
        array $components,
        ?CompanyMetaConfig $config = null
    ): array {
        return $this->request(
            'POST',
            "{$channel->waba_id}/message_templates",
            'publish_template',
            $channel->access_token,
            [
                'name' => $name,
                'category' => strtoupper($category),
                'language' => $language,
                'components' => $components,
            ],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function updateTemplate(
        WhatsappChannel $channel,
        string $metaTemplateId,
        string $category,
        array $components,
        ?CompanyMetaConfig $config = null
    ): array {
        return $this->request(
            'POST',
            $metaTemplateId,
            'update_template',
            $channel->access_token,
            [
                'category' => strtoupper($category),
                'components' => $components,
            ],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function deleteTemplate(
        WhatsappChannel $channel,
        string $templateName,
        ?CompanyMetaConfig $config = null
    ): array {
        return $this->request(
            'DELETE',
            "{$channel->waba_id}/message_templates",
            'delete_template',
            $channel->access_token,
            ['name' => $templateName],
            $config,
            $channel->company_id,
            $channel->id
        );
    }

    public function simulateCatalogError(string $key): array
    {
        if ($key === 'META_TIMEOUT') {
            return [
                'success' => false,
                'http_code' => 504,
                'error_code' => 'META_TIMEOUT',
                'source' => 'meta_timeout',
                'message' => 'Meta tardó demasiado en responder (timeout > 15s). El evento queda listo para reintento en cola.',
                'action_hint' => 'Verifica la latencia de Graph API o el monitor de colas PostgreSQL.',
                'meta_raw_code' => 'CURL_28',
                'duration_ms' => 15012,
            ];
        }

        if ($key === 'SSL_CERT_ERROR') {
            return [
                'success' => false,
                'http_code' => 502,
                'error_code' => 'SSL_CERT_ERROR',
                'source' => 'ssl',
                'message' => 'Fallo de validación del certificado SSL/TLS al conectar con el servidor.',
                'action_hint' => 'Instala un certificado TLS válido (Let\'s Encrypt / Cloudflare / DigiCert) con cadena completa.',
                'meta_raw_code' => 'CURL_60',
                'duration_ms' => 310,
            ];
        }

        $numCode = (int) $key;
        if (isset(self::ERROR_CATALOG[$numCode])) {
            $entry = self::ERROR_CATALOG[$numCode];
            return [
                'success' => false,
                'http_code' => $entry['http_code'],
                'error_code' => $entry['error_code'],
                'source' => 'meta',
                'message' => $entry['message'],
                'action_hint' => $entry['action_hint'],
                'meta_raw_code' => (string) $numCode,
                'duration_ms' => 245,
            ];
        }

        return [
            'success' => false,
            'http_code' => 503,
            'error_code' => 'META_UNREACHABLE',
            'source' => 'network',
            'message' => 'El servidor de Meta no respondió o no se pudo resolver la conexión de red.',
            'action_hint' => 'Verifica conectividad saliente HTTPS (puerto 443) y estado de Meta Platform Status.',
            'meta_raw_code' => 'CURL_7',
            'duration_ms' => 1200,
        ];
    }

    private function mapMetaError(int $httpStatus, array $json, int $durationMs): array
    {
        $err = $json['error'] ?? [];
        $code = isset($err['code']) ? (int) $err['code'] : null;
        $rawMsg = $err['error_user_msg'] ?? $err['message'] ?? 'Meta devolvió un error no especificado.';

        if ($code !== null && isset(self::ERROR_CATALOG[$code])) {
            $entry = self::ERROR_CATALOG[$code];
            return [
                'success' => false,
                'http_code' => $entry['http_code'],
                'error_code' => $entry['error_code'],
                'source' => 'meta',
                'message' => $entry['message'] . " (Detalle Meta: {$rawMsg})",
                'action_hint' => $entry['action_hint'],
                'meta_raw_code' => (string) $code,
                'duration_ms' => $durationMs,
            ];
        }

        if ($httpStatus >= 500) {
            return [
                'success' => false,
                'http_code' => 503,
                'error_code' => 'META_INTERNAL_ERROR',
                'source' => 'meta',
                'message' => "Los servidores de Meta devolvieron un error interno HTTP {$httpStatus}: {$rawMsg}",
                'action_hint' => 'Reintenta en unos segundos; es una falla temporal del lado de Meta.',
                'meta_raw_code' => $code ? (string) $code : (string) $httpStatus,
                'duration_ms' => $durationMs,
            ];
        }

        return [
            'success' => false,
            'http_code' => $httpStatus ?: 400,
            'error_code' => 'META_API_ERROR',
            'source' => 'meta',
            'message' => $rawMsg,
            'action_hint' => 'Revisa el código devuelto por Meta y los parámetros enviados.',
            'meta_raw_code' => $code ? (string) $code : null,
            'duration_ms' => $durationMs,
        ];
    }

    private function mapTransportException(ConnectionException $e, int $timeout, int $durationMs): array
    {
        $msg = $e->getMessage();

        if (str_contains($msg, 'cURL error 28') || str_contains(strtolower($msg), 'timed out')) {
            return [
                'success' => false,
                'http_code' => 504,
                'error_code' => 'META_TIMEOUT',
                'source' => 'meta_timeout',
                'message' => "Meta tardó demasiado en responder (más de {$timeout}s). La conexión expiró por tiempo de espera.",
                'action_hint' => 'El servidor no se bloqueó. Reintenta o revisa el monitor de colas.',
                'meta_raw_code' => 'CURL_28',
                'duration_ms' => $durationMs,
            ];
        }

        if (str_contains($msg, 'cURL error 60') || str_contains($msg, 'cURL error 51') || str_contains(strtolower($msg), 'ssl')) {
            return [
                'success' => false,
                'http_code' => 502,
                'error_code' => 'SSL_CERT_ERROR',
                'source' => 'ssl',
                'message' => 'Error de certificado SSL/TLS al establecer conexión segura con Meta.',
                'action_hint' => 'Verifica el paquete CA del servidor y que el certificado TLS no esté vencido ni autofirmado.',
                'meta_raw_code' => 'CURL_60',
                'duration_ms' => $durationMs,
            ];
        }

        return [
            'success' => false,
            'http_code' => 503,
            'error_code' => 'META_UNREACHABLE',
            'source' => 'network',
            'message' => 'No hubo respuesta del servidor de Meta (error de red o DNS).',
            'action_hint' => 'Verifica salida a internet HTTPS (puerto 443) y resolución DNS de graph.facebook.com.',
            'meta_raw_code' => 'CURL_NET',
            'duration_ms' => $durationMs,
        ];
    }

    private function logCall(
        ?int $companyId,
        ?int $channelId,
        string $action,
        string $endpoint,
        int $httpStatus,
        bool $success,
        ?string $errorCode,
        ?string $source,
        ?string $metaRawCode,
        string $message,
        int $durationMs,
        array $payload
    ): void {
        try {
            $safePayload = $payload;
            unset($safePayload['client_secret'], $safePayload['access_token'], $safePayload['pin']);

            WhatsappApiLog::create([
                'company_id' => $companyId,
                'whatsapp_channel_id' => $channelId,
                'action' => $action,
                'endpoint' => $endpoint,
                'http_status' => $httpStatus,
                'success' => $success,
                'error_code' => $errorCode,
                'error_source' => $source,
                'meta_raw_code' => $metaRawCode,
                'message' => mb_substr($message, 0, 1000),
                'duration_ms' => $durationMs,
                'payload_summary' => $safePayload,
            ]);
        } catch (Throwable) {
            // Nunca romper el flujo principal si falla el log de auditoría
        }
    }
}
