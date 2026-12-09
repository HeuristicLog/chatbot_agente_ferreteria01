<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyMetaWebhookSignature
{
    /**
     * Valida la firma criptografica X-Hub-Signature-256 enviada por Meta
     * usando el cuerpo crudo (raw body) + App Secret + hash_equals().
     */
    public function handle(Request $request, Closure $next): Response
    {
        $signatureHeader = $request->header('X-Hub-Signature-256');
        $appSecret = (string) config('meta.app_secret');

        if (empty($appSecret)) {
            Log::error('META_APP_SECRET no configurado para verificar firma de webhook.');
            return response()->json(['error' => 'Webhook secret not configured'], 500);
        }

        if (!$signatureHeader || !str_starts_with($signatureHeader, 'sha256=')) {
            Log::warning('Webhook rechazado: falta header X-Hub-Signature-256.');
            return response()->json(['error' => 'Missing signature'], 403);
        }

        $rawBody = $request->getContent();
        $expectedSignature = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);

        if (!hash_equals($expectedSignature, $signatureHeader)) {
            Log::warning('Webhook rechazado: firma X-Hub-Signature-256 invalida.');
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        return $next($request);
    }
}
