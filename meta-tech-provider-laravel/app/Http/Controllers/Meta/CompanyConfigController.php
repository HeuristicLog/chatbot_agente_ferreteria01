<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\CompanyMetaConfig;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class CompanyConfigController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $company = $request->user()->company()->with('metaConfig')->first();
        if (!$company) {
            return ApiResponse::error('COMPANY_NOT_FOUND', 'server', 'No hay empresa asociada a este usuario.', 404);
        }

        $config = $company->metaConfig ?: CompanyMetaConfig::create([
            'company_id' => $company->id,
            'graph_version' => 'v21.0',
            'default_connection_type' => 'cloud_api',
            'http_timeout_seconds' => 15,
        ]);

        return ApiResponse::ok([
            'company' => $company,
            'meta_config' => $config,
            'webhook_url' => rtrim($company->domain ? ('https://' . preg_replace('#^https?://#', '', $company->domain)) : config('app.url'), '/') . '/api/meta/webhook',
        ], 'Configuración de empresa cargada.');
    }

    public function update(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'ruc_tax_id' => ['nullable', 'string', 'max:64'],
            'domain' => ['nullable', 'string', 'max:255'],
            'privacy_url' => ['nullable', 'url', 'max:255'],
            'terms_url' => ['nullable', 'url', 'max:255'],
            'business_verified' => ['sometimes', 'boolean'],
            'app_id' => ['nullable', 'string', 'max:64'],
            'app_secret' => ['nullable', 'string', 'max:255'],
            'config_id' => ['nullable', 'string', 'max:64'],
            'webhook_verify_token' => ['nullable', 'string', 'max:255'],
            'graph_version' => ['nullable', 'string', 'max:16'],
            'default_connection_type' => ['nullable', 'in:cloud_api,coexistence'],
            'http_timeout_seconds' => ['nullable', 'integer', 'min:5', 'max:60'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                'VALIDATION_ERROR',
                'validation',
                'Hay campos con formato incorrecto en la configuración.',
                422,
                'Verifica que las URLs empiecen con https:// y los tiempos estén entre 5 y 60 segundos.',
                null,
                null,
                $validator->errors()
            );
        }

        $company = $request->user()->company;
        $company->fill($request->only([
            'name', 'ruc_tax_id', 'domain', 'privacy_url', 'terms_url', 'business_verified',
        ]));
        $company->save();

        $config = $company->metaConfig ?: new CompanyMetaConfig(['company_id' => $company->id]);
        $config->app_id = $request->input('app_id', $config->app_id);
        $config->config_id = $request->input('config_id', $config->config_id);
        $config->graph_version = $request->input('graph_version', $config->graph_version ?: 'v21.0');
        $config->default_connection_type = $request->input('default_connection_type', $config->default_connection_type ?: 'cloud_api');
        $config->http_timeout_seconds = $request->input('http_timeout_seconds', $config->http_timeout_seconds ?: 15);

        // Solo sobrescribir secretos si el usuario ingresó un nuevo valor (se cifran automáticamente con AES-256)
        if ($request->filled('app_secret')) {
            $config->app_secret = trim($request->input('app_secret'));
        }
        if ($request->filled('webhook_verify_token')) {
            $config->webhook_verify_token = trim($request->input('webhook_verify_token'));
        }

        $config->save();

        return ApiResponse::ok([
            'company' => $company->fresh(),
            'meta_config' => $config->fresh(),
        ], 'Configuración guardada y secretos cifrados con AES-256-CBC.');
    }

    /**
     * Valida en vivo el certificado SSL/TLS del dominio de la empresa
     * para confirmar que cumple los requisitos de Meta (TLS válido, no vencido, no autofirmado).
     */
    public function checkSsl(Request $request): JsonResponse
    {
        $company = $request->user()->company;
        $rawDomain = $request->input('domain') ?: $company->domain;

        if (!$rawDomain) {
            return ApiResponse::error(
                'DOMAIN_MISSING',
                'validation',
                'Ingresa primero un dominio HTTPS para verificar su certificado SSL.',
                422
            );
        }

        $host = strtolower(trim(parse_url(str_contains($rawDomain, '://') ? $rawDomain : "https://{$rawDomain}", PHP_URL_HOST) ?: $rawDomain));

        // Protección estricta Anti-SSRF (OWASP A10): prohibir localhost, IPs literales y rangos privados/reservados
        if (
            !$host ||
            $host === 'localhost' ||
            str_ends_with($host, '.local') ||
            str_ends_with($host, '.internal') ||
            filter_var($host, FILTER_VALIDATE_IP) !== false ||
            !preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $host)
        ) {
            return ApiResponse::error(
                'SSRF_DOMAIN_BLOCKED',
                'validation',
                'Dominio rechazado por seguridad: solo se permiten dominios públicos válidos (no IPs ni redes internas).',
                422,
                'Ingresa un dominio público real, por ejemplo: api.tuempresa.com'
            );
        }

        $resolvedIps = @gethostbynamel($host) ?: [];
        if (empty($resolvedIps)) {
            return ApiResponse::error(
                'DNS_RESOLUTION_FAILED',
                'network',
                "No se pudo resolver el DNS público de {$host}.",
                422,
                'Verifica los registros A/CNAME de tu dominio.'
            );
        }

        foreach ($resolvedIps as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return ApiResponse::error(
                    'SSRF_PRIVATE_IP_BLOCKED',
                    'validation',
                    "El dominio {$host} resuelve a una dirección privada/reservada y fue bloqueado por seguridad.",
                    422
                );
            }
        }

        $start = microtime(true);

        try {
            $context = stream_context_create([
                'ssl' => [
                    'capture_peer_cert' => true,
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);

            $client = @stream_socket_client(
                "ssl://{$host}:443",
                $errno,
                $errstr,
                8,
                STREAM_CLIENT_CONNECT,
                $context
            );

            $durationMs = (int) round((microtime(true) - $start) * 1000);

            if (!$client) {
                $company->update(['ssl_status' => 'invalid']);
                return ApiResponse::error(
                    'SSL_HANDSHAKE_FAILED',
                    'ssl',
                    "No se pudo validar SSL en {$host}:443 ({$errstr}).",
                    422,
                    'Meta exige un dominio público con certificado TLS válido (Let\'s Encrypt, Cloudflare o DigiCert). No acepta HTTP ni certificados autofirmados.',
                    (string) $errno,
                    $durationMs
                );
            }

            $params = stream_context_get_params($client);
            fclose($client);
            $cert = openssl_x509_parse($params['options']['ssl']['peer_certificate'] ?? null);

            $validTo = isset($cert['validTo_time_t']) ? date('Y-m-d H:i:s', $cert['validTo_time_t']) : null;
            $issuer = $cert['issuer']['O'] ?? ($cert['issuer']['CN'] ?? 'Autoridad Certificadora');

            $company->update([
                'domain' => $host,
                'ssl_status' => 'valid',
                'ssl_expires_at' => $validTo,
            ]);

            return ApiResponse::ok([
                'host' => $host,
                'ssl_status' => 'valid',
                'issuer' => $issuer,
                'valid_until' => $validTo,
                'subject_cn' => $cert['subject']['CN'] ?? $host,
            ], "Certificado SSL/TLS válido en {$host} (emitido por {$issuer}).", 200, $durationMs);
        } catch (Throwable $e) {
            return ApiResponse::error(
                'SSL_CHECK_ERROR',
                'ssl',
                'Error al inspeccionar el certificado SSL: ' . $e->getMessage(),
                500
            );
        }
    }
}
