<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\SlaMetricEvent;
use App\Models\SlaPolicy;
use App\Models\Taggable;
use App\Models\User;
use App\Models\UserFavorite;
use App\Models\UserItemOrder;
use App\Models\WhatsappChannel;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use App\Models\WhatsappUsageRecord;
use App\Services\AuditService;
use App\Services\CloudflareR2StorageService;
use App\Services\LexoRankService;
use App\Services\MetaApiWrapper;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Bandeja de Entrada Omnicanal estilo Chatwoot:
 * - Favoritos fijados por usuario (`user_favorites`)
 * - Ordenamiento LexoRank por usuario (`user_item_orders`)
 * - Etiquetas Globales y Personales (`taggables`)
 * - Notas privadas internas (`is_private_note`)
 * - Cálculo automático de SLA al segundo (`sla_metrics_events`) y Auditoría (`audit_logs`)
 */
class InboxController extends Controller
{
    public function __construct(
        private readonly MetaApiWrapper $meta,
        private readonly CloudflareR2StorageService $r2,
        private readonly LexoRankService $lexo
    ) {
    }

    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $companyId = $user->company_id;
        $search = trim((string) $request->query('q', ''));
        $filter = (string) $request->query('filter', 'all'); // all | favorites | mine | unassigned | open | pending | resolved
        $tagId = $request->query('tag_id');
        $sortBy = (string) $request->query('sort', 'lexorank'); // lexorank | recent

        $favoriteMap = UserFavorite::where('user_id', $user->id)
            ->where('favorable_type', 'conversation')
            ->get()
            ->keyBy('favorable_id');

        $orderMap = UserItemOrder::where('company_id', $companyId)
            ->where('user_id', $user->id)
            ->where('orderable_type', 'conversation')
            ->where('group_key', 'inbox')
            ->pluck('lexo_rank', 'orderable_id');

        $query = WhatsappConversation::with([
            'channel:id,uid,business_name,display_phone,connection_type,mps_limit',
            'assignedAgent:id,name,email',
            'slaPolicy:id,name,first_response_target_seconds,resolution_target_seconds',
        ])->where('company_id', $companyId);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('contact_phone', 'ilike', "%{$search}%")
                    ->orWhere('contact_name', 'ilike', "%{$search}%")
                    ->orWhere('last_message_preview', 'ilike', "%{$search}%");
            });
        }

        if ($filter === 'favorites') {
            $query->whereIn('id', $favoriteMap->keys()->all() ?: [-1]);
        } elseif ($filter === 'mine') {
            $query->where('assigned_user_id', $user->id);
        } elseif ($filter === 'unassigned') {
            $query->whereNull('assigned_user_id');
        } elseif (in_array($filter, ['open', 'pending', 'resolved', 'snoozed'], true)) {
            $query->where('status', $filter);
        }

        if ($tagId) {
            $taggedIds = Taggable::where('company_id', $companyId)
                ->where('taggable_type', 'conversation')
                ->where('tag_id', (int) $tagId)
                ->pluck('taggable_id')
                ->all();
            $query->whereIn('id', $taggedIds ?: [-1]);
        }

        $conversations = $query->limit(100)->get();

        // Cargar etiquetas polimórficas (solo globales + personales de este usuario)
        $convIds = $conversations->pluck('id')->all();
        $taggables = empty($convIds) ? collect() : Taggable::with('tag')
            ->where('company_id', $companyId)
            ->where('taggable_type', 'conversation')
            ->whereIn('taggable_id', $convIds)
            ->get()
            ->filter(fn (Taggable $t) => $t->tag && ($t->tag->scope === 'global' || $t->tag->user_id === $user->id))
            ->groupBy('taggable_id');

        $enriched = $conversations->map(function (WhatsappConversation $c) use ($favoriteMap, $orderMap, $taggables) {
            $fav = $favoriteMap->get($c->id);
            $arr = $c->toArray();
            $arr['is_favorite'] = (bool) $fav;
            $arr['favorite_rank'] = $fav?->lexo_rank;
            $arr['user_lexo_rank'] = $orderMap->get($c->id, $c->lexo_rank ?: '0|hzzzzz:');
            $arr['tags'] = ($taggables->get($c->id) ?? collect())->map(fn (Taggable $t) => $t->tag)->values();
            return $arr;
        });

        // Favoritos fijados del usuario SIEMPRE arriba; luego orden por LexoRank o actividad reciente
        $sorted = $enriched->sort(function (array $a, array $b) use ($sortBy) {
            if ($a['is_favorite'] !== $b['is_favorite']) {
                return $a['is_favorite'] ? -1 : 1;
            }
            if ($a['is_favorite'] && $b['is_favorite']) {
                $cmpFav = strcmp((string) $a['favorite_rank'], (string) $b['favorite_rank']);
                if ($cmpFav !== 0) {
                    return $cmpFav;
                }
            }
            if ($sortBy === 'lexorank') {
                $cmp = strcmp((string) $a['user_lexo_rank'], (string) $b['user_lexo_rank']);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }
            return strcmp((string) ($b['last_message_at'] ?? ''), (string) ($a['last_message_at'] ?? ''));
        })->values();

        return ApiResponse::ok([
            'conversations' => $sorted,
            'storage' => $this->r2->statusSummary(),
        ], 'Bandeja de entrada Chatwoot cargada.');
    }

    public function messages(Request $request, int $conversationId): JsonResponse
    {
        $user = $request->user();
        $companyId = $user->company_id;
        $conversation = WhatsappConversation::with([
            'channel:id,uid,business_name,display_phone,connection_type,mps_limit',
            'assignedAgent:id,name,email',
            'slaPolicy:id,name,first_response_target_seconds,next_response_target_seconds,resolution_target_seconds',
        ])->where('company_id', $companyId)->find($conversationId);

        if (!$conversation) {
            return ApiResponse::error('CONVERSATION_NOT_FOUND', 'validation', 'Conversación no encontrada.', 404);
        }

        if ($conversation->unread_count > 0) {
            $conversation->update(['unread_count' => 0]);
        }

        $messages = WhatsappMessage::with('sender:id,name,email')
            ->where('company_id', $companyId)
            ->where('whatsapp_conversation_id', $conversation->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(150)
            ->get();

        $tags = Taggable::with('tag')
            ->where('company_id', $companyId)
            ->where('taggable_type', 'conversation')
            ->where('taggable_id', $conversation->id)
            ->get()
            ->filter(fn (Taggable $t) => $t->tag && ($t->tag->scope === 'global' || $t->tag->user_id === $user->id))
            ->map(fn (Taggable $t) => $t->tag)
            ->values();

        $isFav = UserFavorite::where('user_id', $user->id)
            ->where('favorable_type', 'conversation')
            ->where('favorable_id', $conversation->id)
            ->exists();

        $convArr = $conversation->fresh(['channel:id,uid,business_name,display_phone,connection_type,mps_limit', 'assignedAgent:id,name,email', 'slaPolicy'])->toArray();
        $convArr['is_favorite'] = $isFav;
        $convArr['tags'] = $tags;

        return ApiResponse::ok([
            'conversation' => $convArr,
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

        $user = $request->user();
        $channel = WhatsappChannel::where('company_id', $user->company_id)->find($request->integer('whatsapp_channel_id'));
        if (!$channel) {
            return ApiResponse::error('CHANNEL_NOT_FOUND', 'validation', 'Canal no encontrado.', 404);
        }

        $defaultPolicy = SlaPolicy::where('company_id', $user->company_id)->where('is_default', true)->first();
        $lastRank = WhatsappConversation::where('company_id', $user->company_id)->max('lexo_rank');

        $cleanPhone = preg_replace('/\D+/', '', $request->input('contact_phone'));
        $conv = WhatsappConversation::firstOrCreate(
            ['whatsapp_channel_id' => $channel->id, 'contact_phone' => $cleanPhone],
            [
                'company_id' => $user->company_id,
                'assigned_user_id' => $user->id,
                'sla_policy_id' => $defaultPolicy?->id,
                'contact_name' => $request->input('contact_name') ?: $cleanPhone,
                'last_message_preview' => 'Conversación iniciada',
                'last_message_at' => now(),
                'status' => 'open',
                'priority' => 'normal',
                'lexo_rank' => $lastRank ? $this->lexo->after($lastRank) : $this->lexo->initial(),
            ]
        );

        AuditService::record($user->company_id, $user->id, 'conversation.started', 'conversation', $conv->id, null, ['phone' => $cleanPhone], $request);

        return ApiResponse::ok($conv->load('channel:id,business_name,display_phone,connection_type,mps_limit'), 'Conversación lista.', 201);
    }

    /**
     * Actualiza asignación de agente, estado (open/pending/resolved/snoozed), prioridad y registra SLA de resolución.
     */
    public function updateConversation(Request $request, int $conversationId): JsonResponse
    {
        $user = $request->user();
        $conv = WhatsappConversation::with('slaPolicy')
            ->where('company_id', $user->company_id)
            ->find($conversationId);

        if (!$conv) {
            return ApiResponse::error('CONVERSATION_NOT_FOUND', 'validation', 'Conversación no encontrada.', 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => ['sometimes', 'in:open,pending,resolved,snoozed'],
            'priority' => ['sometimes', 'in:low,normal,high,urgent'],
            'assigned_user_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Valores inválidos para actualizar conversación.', 422, null, null, null, $validator->errors());
        }

        $old = $conv->only(['status', 'priority', 'assigned_user_id']);

        if ($request->has('assigned_user_id')) {
            $agentId = $request->input('assigned_user_id');
            if ($agentId !== null && !User::where('company_id', $user->company_id)->where('id', $agentId)->exists()) {
                return ApiResponse::error('AGENT_NOT_FOUND', 'validation', 'El agente no pertenece a esta empresa.', 422);
            }
            $conv->assigned_user_id = $agentId;
        }

        if ($request->filled('priority')) {
            $conv->priority = $request->input('priority');
        }

        if ($request->filled('status')) {
            $newStatus = $request->input('status');
            if ($conv->status === 'resolved' && $newStatus === 'open') {
                $conv->reopen_count = ($conv->reopen_count ?? 0) + 1;
            }
            if ($newStatus === 'resolved' && $conv->status !== 'resolved') {
                $now = now();
                $conv->resolved_at = $now;
                $startRef = $conv->first_inbound_at ?: $conv->created_at;
                $resSec = max(1, (int) $startRef->diffInSeconds($now));
                $targetSec = $conv->slaPolicy?->resolution_target_seconds ?? 3600;
                $breached = $resSec > $targetSec;

                $conv->resolution_time_seconds = $resSec;
                $conv->sla_resolution_breached = $breached;
                if ($breached) {
                    $conv->sla_status = 'breached';
                }

                SlaMetricEvent::create([
                    'company_id' => $user->company_id,
                    'whatsapp_conversation_id' => $conv->id,
                    'agent_user_id' => $user->id,
                    'event_type' => 'resolution',
                    'inbound_at' => $startRef,
                    'responded_at' => $now,
                    'response_seconds' => $resSec,
                    'target_seconds' => $targetSec,
                    'breached' => $breached,
                    'occurred_date' => $now->toDateString(),
                    'occurred_hour' => (int) $now->format('G'),
                    'created_at' => $now,
                ]);
            }
            $conv->status = $newStatus;
        }

        $conv->save();

        AuditService::record(
            $user->company_id,
            $user->id,
            'conversation.updated',
            'conversation',
            $conv->id,
            $old,
            $conv->only(['status', 'priority', 'assigned_user_id']),
            $request
        );

        return ApiResponse::ok($conv->fresh(['assignedAgent:id,name,email', 'slaPolicy']), 'Conversación actualizada.');
    }

    public function reply(Request $request, int $conversationId): JsonResponse
    {
        $user = $request->user();
        $company = $user->company;
        $conversation = WhatsappConversation::with(['channel', 'slaPolicy'])
            ->where('company_id', $company->id)
            ->find($conversationId);

        if (!$conversation || !$conversation->channel) {
            return ApiResponse::error('CONVERSATION_NOT_FOUND', 'validation', 'Conversación no encontrada.', 404);
        }

        $validator = Validator::make($request->all(), [
            'type' => ['required', 'in:text,template,private_note'],
            'body' => ['required_if:type,text,private_note', 'nullable', 'string', 'max:4096'],
            'template_name' => ['required_if:type,template', 'nullable', 'string', 'max:128'],
            'language' => ['nullable', 'string', 'max:16'],
            'parameters' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa el contenido del mensaje.', 422, null, null, null, $validator->errors());
        }

        $type = $request->input('type');
        $now = now();

        // 1. Nota Privada Interna estilo Chatwoot (NO se envía a WhatsApp/Meta)
        if ($type === 'private_note') {
            $noteBody = trim((string) $request->input('body'));
            $msg = WhatsappMessage::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $conversation->id,
                'sender_user_id' => $user->id,
                'direction' => 'outbound',
                'is_private_note' => true,
                'type' => 'text',
                'body' => $noteBody,
                'delivery_status' => 'internal',
                'sent_at' => $now,
            ]);

            AuditService::record($company->id, $user->id, 'note.created', 'conversation', $conversation->id, null, ['message_id' => $msg->id], $request);

            return ApiResponse::ok(['message' => $msg->load('sender:id,name,email')], 'Nota privada guardada para el equipo.');
        }

        // 2. Mensaje real hacia Meta WhatsApp Cloud API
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

        // Cálculo exacto de tiempo de respuesta SLA al segundo
        $responseSeconds = null;
        if ($conversation->last_inbound_at) {
            $responseSeconds = max(1, (int) $conversation->last_inbound_at->diffInSeconds($now));
        }

        $msg = WhatsappMessage::create([
            'company_id' => $company->id,
            'whatsapp_conversation_id' => $conversation->id,
            'sender_user_id' => $user->id,
            'wamid' => $wamid,
            'direction' => 'outbound',
            'is_private_note' => false,
            'type' => $type,
            'body' => $preview,
            'template_name' => $type === 'template' ? $request->input('template_name') : null,
            'delivery_status' => $res['success'] ? 'sent' : 'failed',
            'response_time_seconds' => $responseSeconds,
            'error_code' => $res['success'] ? null : ($res['error_code'] ?? 'META_ERROR'),
            'sent_at' => $now,
        ]);

        // Actualizar contadores y SLA en la conversación
        $conversation->last_message_preview = mb_substr($preview, 0, 140);
        $conversation->last_message_at = $now;
        $conversation->last_outbound_at = $now;
        $conversation->messages_outbound_count = ($conversation->messages_outbound_count ?? 0) + 1;
        if (!$conversation->assigned_user_id) {
            $conversation->assigned_user_id = $user->id;
        }

        if ($responseSeconds !== null && $res['success']) {
            $isFirst = $conversation->first_response_at === null;
            $targetSec = $isFirst
                ? ($conversation->slaPolicy?->first_response_target_seconds ?? 300)
                : ($conversation->slaPolicy?->next_response_target_seconds ?? 600);
            $breached = $responseSeconds > $targetSec;

            if ($isFirst) {
                $conversation->first_response_at = $now;
                $conversation->first_response_time_seconds = $responseSeconds;
                $conversation->sla_first_response_breached = $breached;
            }

            if ($breached) {
                $conversation->sla_status = 'breached';
            } elseif ($responseSeconds > ($targetSec * 0.8)) {
                $conversation->sla_status = 'warning';
            }

            SlaMetricEvent::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $conversation->id,
                'agent_user_id' => $user->id,
                'event_type' => $isFirst ? 'first_response' : 'subsequent_response',
                'inbound_at' => $conversation->last_inbound_at,
                'responded_at' => $now,
                'response_seconds' => $responseSeconds,
                'target_seconds' => $targetSec,
                'breached' => $breached,
                'occurred_date' => $now->toDateString(),
                'occurred_hour' => (int) $now->format('G'),
                'created_at' => $now,
            ]);

            $avg = (int) round(
                SlaMetricEvent::where('whatsapp_conversation_id', $conversation->id)->avg('response_seconds') ?: $responseSeconds
            );
            $conversation->avg_response_time_seconds = $avg;
        }

        $conversation->save();

        if ($res['success']) {
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', $category, $wamid);
            return ApiResponse::ok(
                ['message' => $msg->load('sender:id,name,email'), 'response_time_seconds' => $responseSeconds, 'meta' => $res['data']],
                'Mensaje enviado y métricas SLA registradas.',
                200,
                $res['duration_ms'] ?? null
            );
        }

        return ApiResponse::fromWrapperResult($res);
    }
}
