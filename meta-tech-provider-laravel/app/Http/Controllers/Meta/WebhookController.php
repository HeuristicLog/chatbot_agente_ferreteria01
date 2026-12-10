<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMetaWebhookJob;
use App\Models\CompanyMetaConfig;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        $validTokens = CompanyMetaConfig::whereNotNull('webhook_verify_token')
            ->get()
            ->map(fn (CompanyMetaConfig $c) => $c->webhook_verify_token)
            ->filter()
            ->values()
            ->all();

        $fallback = config('meta.webhook_verify_token');
        if ($fallback) {
            $validTokens[] = $fallback;
        }

        if ($mode === 'subscribe' && $token) {
            foreach (array_unique($validTokens) as $expected) {
                if (hash_equals((string) $expected, (string) $token)) {
                    return response((string) $challenge, 200)
                        ->header('Content-Type', 'text/plain');
                }
            }
        }

        return response('Forbidden: Verify token inválido.', 403)
            ->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): JsonResponse
    {
        $payload = $request->all();

        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return ApiResponse::ok(['ignored' => true], 'Evento ignorado (no es whatsapp_business_account).');
        }

        // Encolar en PostgreSQL (driver database, SIN Redis) y responder 200 OK en < 100ms
        ProcessMetaWebhookJob::dispatch($payload);

        return ApiResponse::ok(['queued' => true, 'queue_driver' => config('queue.default')], 'Webhook encolado en PostgreSQL correctamente.');
    }
}
