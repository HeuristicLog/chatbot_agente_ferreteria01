<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappChannel;
use App\Models\WhatsappWebhookEvent;
use App\Services\MetaApiWrapper;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MessagingController extends Controller
{
    public function __construct(private readonly MetaApiWrapper $meta)
    {
    }

    public function sendText(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'whatsapp_channel_id' => ['required', 'integer'],
            'to' => ['required', 'string', 'min:8', 'max:20'],
            'body' => ['required', 'string', 'max:4096'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa el número destino y el mensaje.', 422, null, null, null, $validator->errors());
        }

        $company = $request->user()->company;
        $channel = WhatsappChannel::where('company_id', $company->id)
            ->find($request->integer('whatsapp_channel_id'));

        if (!$channel) {
            return ApiResponse::error('CHANNEL_NOT_FOUND', 'validation', 'Canal no encontrado.', 404);
        }

        $res = $this->meta->sendText($channel, $request->input('to'), $request->input('body'), $company->metaConfig);

        return ApiResponse::fromWrapperResult($res);
    }

    public function sendTemplate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'whatsapp_channel_id' => ['required', 'integer'],
            'to' => ['required', 'string', 'min:8', 'max:20'],
            'template_name' => ['required', 'string', 'max:128'],
            'language' => ['required', 'string', 'max:16'],
            'parameters' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los datos de envío de plantilla.', 422, null, null, null, $validator->errors());
        }

        $company = $request->user()->company;
        $channel = WhatsappChannel::where('company_id', $company->id)
            ->find($request->integer('whatsapp_channel_id'));

        if (!$channel) {
            return ApiResponse::error('CHANNEL_NOT_FOUND', 'validation', 'Canal no encontrado.', 404);
        }

        $res = $this->meta->sendTemplate(
            $channel,
            $request->input('to'),
            $request->input('template_name'),
            $request->input('language'),
            $request->input('parameters', []),
            $company->metaConfig
        );

        return ApiResponse::fromWrapperResult($res);
    }

    public function monitor(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;

        $logs = WhatsappApiLog::where('company_id', $companyId)
            ->orderByDesc('id')
            ->limit(40)
            ->get();

        $companyPhoneIds = WhatsappChannel::where('company_id', $companyId)
            ->pluck('phone_number_id')
            ->all();

        // Aislamiento estricto Multi-Tenant (Anti-IDOR OWASP A01): solo webhooks de esta empresa
        $webhooks = empty($companyPhoneIds)
            ? collect()
            : WhatsappWebhookEvent::whereIn('phone_number_id', $companyPhoneIds)
                ->orderByDesc('id')
                ->limit(25)
                ->get();

        $pendingJobs = DB::table('jobs')->count();
        $failedJobs = DB::table('failed_jobs')->count();

        return ApiResponse::ok([
            'queue' => [
                'driver' => config('queue.default'),
                'pending_jobs' => $pendingJobs,
                'failed_jobs' => $failedJobs,
                'redis_enabled' => false,
            ],
            'api_logs' => $logs,
            'webhook_events' => $webhooks,
            'error_catalog' => MetaApiWrapper::ERROR_CATALOG,
        ], 'Monitor de estados, errores y colas PostgreSQL cargado.');
    }

    public function simulateError(Request $request): JsonResponse
    {
        $key = (string) $request->input('error_key', 'META_TIMEOUT');
        $result = $this->meta->simulateCatalogError($key);

        WhatsappApiLog::create([
            'company_id' => $request->user()->company_id,
            'action' => 'diagnostic_simulation',
            'endpoint' => 'meta/wrapper/test',
            'http_status' => $result['http_code'],
            'success' => false,
            'error_code' => $result['error_code'],
            'error_source' => $result['source'],
            'meta_raw_code' => $result['meta_raw_code'],
            'message' => $result['message'],
            'duration_ms' => $result['duration_ms'],
            'payload_summary' => ['simulated_key' => $key],
        ]);

        return ApiResponse::fromWrapperResult($result);
    }
}
