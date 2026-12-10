<?php

namespace App\Http\Middleware;

use App\Models\CompanyMetaConfig;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyMetaWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $signatureHeader = $request->header('X-Hub-Signature-256', '');
        if (!$signatureHeader || !str_starts_with($signatureHeader, 'sha256=')) {
            return ApiResponse::error(
                'WEBHOOK_SIGNATURE_MISSING',
                'auth',
                'Cabecera X-Hub-Signature-256 ausente o mal formada.',
                403,
                'Solo Meta puede invocar este endpoint firmando el cuerpo con App Secret.'
            );
        }

        $rawBody = $request->getContent();

        // Validar contra cualquier App Secret configurado por empresa (o fallback global .env)
        $secrets = CompanyMetaConfig::whereNotNull('app_secret')
            ->get()
            ->map(fn (CompanyMetaConfig $c) => $c->app_secret)
            ->filter()
            ->values()
            ->all();

        $fallbackSecret = config('meta.app_secret');
        if ($fallbackSecret) {
            $secrets[] = $fallbackSecret;
        }

        foreach (array_unique($secrets) as $secret) {
            $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
            if (hash_equals($expected, $signatureHeader)) {
                return $next($request);
            }
        }

        return ApiResponse::error(
            'WEBHOOK_SIGNATURE_INVALID',
            'auth',
            'Firma HMAC-SHA256 del Webhook inválida.',
            403,
            'Verifica que el App Secret configurado en la empresa coincida con el de Meta for Developers.'
        );
    }
}
