<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappChannel;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use App\Models\WhatsappUsageRecord;
use App\Services\CloudflareR2StorageService;
use App\Services\MetaApiWrapper;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class InboxController extends Controller
{
    public function __construct(
        private readonly MetaApiWrapper $meta,
        private readonly CloudflareR2StorageService $r2
    ) {
    }

    public function conversations(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;
        $search = trim((string) $request->query('q', ''));

        $query = WhatsappConversation::with('channel:id,business_name,display_phone,connection_type,mps_limit')
            ->where('company_id', $companyId)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('contact_phone', 'ilike', "%{$search}%")
                    ->orWhere('contact_name', 'ilike', "%{$search}%");
            });
        }

        return ApiResponse::ok([
            'conversations' => $query->limit(50)->get(),
            'storage' => $this->r2->statusSummary(),
        ], 'Bandeja de entrada cargada.');
    }

    public function messages(Request $request, int $conversationId): JsonResponse
    {
        $companyId = $request->user()->company_id;
        $conversation = WhatsappConversation::with('channel:id,business_name,display_phone,connection_type,mps_limit')
            ->where('company_id', $companyId)
            ->find($conversationId);

        if (!$conversation) {
            return ApiResponse::error('CONVERSATION_NOT_FOUND', 'validation', 'Conversación no encontrada.', 404);
        }

        if ($conversation->unread_count > 0) {
            $conversation->update(['unread_count' => 0]);
        }

        $messages = WhatsappMessage::where('company_id', $companyId)
            ->where('whatsapp_conversation_id', $conversation->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(100)
            ->get();

        return ApiResponse::ok([
            'conversation' => $conversation->fresh(['channel:id,business_name,display_phone,connection_type,mps_limit']),
            'messages' => $messages,
        ], 'Historial de conversación cargado.');
    }

    public function startConversation(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'whatsapp_channel_id' => ['required', 'integer'],
            'contact_phone' => ['required', 'string', 'min:8', 'max:24'],
            'contact_name' => ['nullable', 'string', 'max:160'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los datos del contacto.', 422, null, null, null, $validator->errors());
        }

        $companyId = $request->user()->company_id;
        $channel = WhatsappChannel::where('company_id', $companyId)->find($request->integer('whatsapp_channel_id'));
        if (!$channel) {
            return ApiResponse::error('CHANNEL_NOT_FOUND', 'validation', 'Canal no encontrado.', 404);
        }

        $cleanPhone = preg_replace('/\D+/', '', $request->input('contact_phone'));
        $conv = WhatsappConversation::firstOrCreate(
            ['whatsapp_channel_id' => $channel->id, 'contact_phone' => $cleanPhone],
            [
                'company_id' => $companyId,
                'contact_name' => $request->input('contact_name') ?: $cleanPhone,
                'last_message_preview' => 'Conversación iniciada',
                'last_message_at' => now(),
                'status' => 'open',
            ]
        );

        return ApiResponse::ok($conv->load('channel:id,business_name,display_phone,connection_type,mps_limit'), 'Conversación lista.', 201);
    }

    public function reply(Request $request, int $conversationId): JsonResponse
    {
        $company = $request->user()->company;
        $conversation = WhatsappConversation::with('channel')
            ->where('company_id', $company->id)
            ->find($conversationId);

        if (!$conversation || !$conversation->channel) {
            return ApiResponse::error('CONVERSATION_NOT_FOUND', 'validation', 'Conversación no encontrada.', 404);
        }

        $validator = Validator::make($request->all(), [
            'type' => ['required', 'in:text,template'],
            'body' => ['required_if:type,text', 'nullable', 'string', 'max:4096'],
            'template_name' => ['required_if:type,template', 'nullable', 'string', 'max:128'],
            'language' => ['nullable', 'string', 'max:16'],
            'parameters' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa el contenido del mensaje.', 422, null, null, null, $validator->errors());
        }

        $type = $request->input('type');
        $channel = $conversation->channel;
        $category = 'service';

        if ($type === 'template') {
            $tplName = $request->input('template_name');
            $lang = $request->input('language', 'es');
            $params = $request->input('parameters', []);

            $tplModel = WhatsappTemplate::where('company_id', $company->id)->where('name', $tplName)->first();
            $category = strtolower($tplModel?->category ?: 'utility');

            $res = $this->meta->sendTemplate($channel, $conversation->contact_phone, $tplName, $lang, $params, $company->metaConfig);
            $preview = "[Plantilla: {$tplName}]";
        } else {
            $textBody = trim((string) $request->input('body'));
            $res = $this->meta->sendText($channel, $conversation->contact_phone, $textBody, $company->metaConfig);
            $preview = $textBody;
        }

        $wamid = $res['data']['messages'][0]['id'] ?? null;

        $msg = WhatsappMessage::create([
            'company_id' => $company->id,
            'whatsapp_conversation_id' => $conversation->id,
            'wamid' => $wamid,
            'direction' => 'outbound',
            'type' => $type,
            'body' => $preview,
            'template_name' => $type === 'template' ? $request->input('template_name') : null,
            'delivery_status' => $res['success'] ? 'sent' : 'failed',
            'error_code' => $res['success'] ? null : ($res['error_code'] ?? 'META_ERROR'),
        ]);

        $conversation->update([
            'last_message_preview' => mb_substr($preview, 0, 140),
            'last_message_at' => now(),
        ]);

        if ($res['success']) {
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', $category, $wamid);
            return ApiResponse::ok(['message' => $msg, 'meta' => $res['data']], 'Mensaje enviado y guardado en historial.', 200, $res['duration_ms'] ?? null);
        }

        return ApiResponse::fromWrapperResult($res);
    }
}
