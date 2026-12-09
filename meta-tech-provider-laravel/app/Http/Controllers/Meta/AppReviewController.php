<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappChannel;
use App\Models\WhatsappWebhookEvent;
use App\Services\MetaGraphService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class AppReviewController extends Controller
{
    public function __construct(private MetaGraphService $meta) {}

    /**
     * Video 1 App Review (whatsapp_business_messaging): Enviar mensaje.
     */
    public function sendMessage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone_number_id' => 'required|string|exists:whatsapp_channels,phone_number_id',
            'to'              => 'required|string|min:8|max:25',
            'message'         => 'required|string|max:1024',
        ]);

        try {
            $channel = WhatsappChannel::where('phone_number_id', $validated['phone_number_id'])->firstOrFail();
            $result = $this->meta->sendTextMessage($channel, $validated['to'], $validated['message']);
            $wamid = $result['messages'][0]['id'] ?? null;

            WhatsappWebhookEvent::create([
                'wamid'           => $wamid,
                'waba_id'         => $channel->waba_id,
                'phone_number_id' => $channel->phone_number_id,
                'field'           => 'messages',
                'direction'       => 'outbound',
                'contact_phone'   => preg_replace('/\D+/', '', $validated['to']),
                'message_body'    => $validated['message'],
                'delivery_status' => 'sent',
                'raw_payload'     => $result,
            ]);

            return response()->json(['success' => true, 'data' => $result]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Video 1 App Review: Listar mensajes enviados y respuestas recibidas por Webhook.
     */
    public function listMessages(Request $request): JsonResponse
    {
        $query = WhatsappWebhookEvent::where('field', 'messages')->orderByDesc('created_at')->limit(50);
        if ($request->filled('phone_number_id')) {
            $query->where('phone_number_id', $request->query('phone_number_id'));
        }
        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    /**
     * Video 2 App Review (whatsapp_business_management): Listar plantillas de la WABA.
     */
    public function listTemplates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone_number_id' => 'required|string|exists:whatsapp_channels,phone_number_id',
        ]);

        try {
            $channel = WhatsappChannel::where('phone_number_id', $validated['phone_number_id'])->firstOrFail();
            $result = $this->meta->listTemplates($channel);
            return response()->json(['success' => true, 'data' => $result['data'] ?? []]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Video 2 App Review (whatsapp_business_management): Crear nueva plantilla en Meta.
     */
    public function createTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone_number_id' => 'required|string|exists:whatsapp_channels,phone_number_id',
            'name'            => 'required|string|min:3|max:60',
            'category'        => 'required|in:UTILITY,MARKETING,AUTHENTICATION',
            'language'        => 'required|string|max:10',
            'body_text'       => 'required|string|min:5|max:1024',
        ]);

        try {
            $channel = WhatsappChannel::where('phone_number_id', $validated['phone_number_id'])->firstOrFail();
            $result = $this->meta->createTemplate(
                $channel,
                $validated['name'],
                $validated['category'],
                $validated['language'],
                $validated['body_text']
            );
            return response()->json(['success' => true, 'data' => $result]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
