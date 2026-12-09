<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMetaWebhookJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WebhookController extends Controller
{
    /**
     * GET /api/meta/webhook — Verificacion del Webhook por Meta.
     */
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
        $token = $request->query('hub_verify_token') ?? $request->query('hub.verify_token');
        $challenge = $request->query('hub_challenge') ?? $request->query('hub.challenge');

        if ($mode === 'subscribe' && hash_equals((string) config('meta.verify_token'), (string) $token)) {
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * POST /api/meta/webhook — Protegido por VerifyMetaWebhookSignature (X-Hub-Signature-256).
     * Encola en Redis y responde HTTP 200 OK en milisegundos (< 5s exigido por Meta).
     */
    public function receive(Request $request): JsonResponse
    {
        $payload = $request->json()->all();
        ProcessMetaWebhookJob::dispatch($payload);

        return response()->json(['status' => 'queued'], 200);
    }
}
