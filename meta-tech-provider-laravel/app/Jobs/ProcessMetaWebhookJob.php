<?php

namespace App\Jobs;

use App\Models\WhatsappChannel;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappUsageRecord;
use App\Models\WhatsappWebhookEvent;
use App\Services\CloudflareR2StorageService;
use App\Services\OfferWindowGuardService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Worker de cola nativa de Laravel en PostgreSQL (SIN Redis).
 * - Soporta Cloud API (`messages`) y Coexistencia (`smb_message_echoes`, `smb_app_state_sync`, `history`).
 * - Alimenta en automático la Bandeja de Entrada (texto en PostgreSQL + multimedia hacia Cloudflare R2)
 *   y renueva la ventana oficial de 24 horas de Meta.
 */
class ProcessMetaWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [5, 15, 60];

    public function __construct(public readonly array $payload)
    {
        $this->onQueue('meta-webhooks');
    }

    public function handle(CloudflareR2StorageService $r2): void
    {
        foreach ($this->payload['entry'] ?? [] as $entry) {
            $wabaId = $entry['id'] ?? null;

            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? 'unknown';
                $value = $change['value'] ?? [];

                match ($field) {
                    'messages' => $this->handleMessages($wabaId, $value, $r2),
                    'smb_message_echoes' => $this->handleCoexistenceEchoes($wabaId, $value),
                    'smb_app_state_sync' => $this->handleCoexistenceStateSync($wabaId, $value),
                    'history' => $this->handleCoexistenceHistory($wabaId, $value),
                    default => Log::info("Meta Webhook campo no manejado: {$field}", ['waba_id' => $wabaId]),
                };
            }
        }
    }

    private function handleMessages(?string $wabaId, array $value, CloudflareR2StorageService $r2): void
    {
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;
        $channel = $phoneNumberId ? WhatsappChannel::where('phone_number_id', $phoneNumberId)->first() : null;
        $contactName = $value['contacts'][0]['profile']['name'] ?? null;

        foreach ($value['messages'] ?? [] as $message) {
            $wamid = $message['id'] ?? null;
            if (!$wamid) {
                continue;
            }

            $event = WhatsappWebhookEvent::firstOrCreate(
                ['wamid' => $wamid],
                [
                    'waba_id' => $wabaId,
                    'phone_number_id' => $phoneNumberId,
                    'field' => 'messages',
                    'event_type' => $message['type'] ?? 'text',
                    'from_number' => $message['from'] ?? null,
                    'status' => 'received',
                    'payload' => $message,
                    'processed_at' => now(),
                ]
            );

            if ($event->wasRecentlyCreated && $channel && $channel->company_id) {
                $this->storeInboundInboxMessage($channel, $message, $contactName, $r2);
            }
        }

        foreach ($value['statuses'] ?? [] as $statusObj) {
            $wamid = $statusObj['id'] ?? null;
            $status = $statusObj['status'] ?? null;
            if (!$wamid || !$status) {
                continue;
            }

            WhatsappWebhookEvent::updateOrCreate(
                ['wamid' => $wamid],
                [
                    'waba_id' => $wabaId,
                    'phone_number_id' => $phoneNumberId,
                    'field' => 'messages',
                    'event_type' => 'status',
                    'status' => $status,
                    'payload' => $statusObj,
                    'processed_at' => now(),
                ]
            );

            WhatsappMessage::where('wamid', $wamid)->update(['delivery_status' => $status]);
        }
    }

    private function storeInboundInboxMessage(
        WhatsappChannel $channel,
        array $message,
        ?string $contactName,
        CloudflareR2StorageService $r2
    ): void {
        $from = preg_replace('/\D+/', '', (string) ($message['from'] ?? ''));
        if (!$from) {
            return;
        }

        $type = $message['type'] ?? 'text';
        $body = match ($type) {
            'text' => $message['text']['body'] ?? '',
            'image' => $message['image']['caption'] ?? '[Imagen recibida]',
            'audio' => '[Nota de voz / Audio recibido]',
            'video' => $message['video']['caption'] ?? '[Video recibido]',
            'document' => $message['document']['filename'] ?? '[Documento recibido]',
            default => "[Mensaje {$type}]",
        };

        $mediaKey = null;
        $mediaMime = null;
        $mediaSize = null;
        if (in_array($type, ['image', 'audio', 'video', 'document'], true)) {
            $mediaId = $message[$type]['id'] ?? null;
            if ($mediaId && $channel->access_token) {
                $r2Res = $r2->ingestFromMetaMedia($channel->company_id, $mediaId, $channel->access_token);
                if ($r2Res['ok'] ?? false) {
                    $mediaKey = $r2Res['r2_key'] ?? null;
                    $mediaMime = $r2Res['mime'] ?? null;
                    $mediaSize = $r2Res['size'] ?? null;
                }
            }
        }

        // Usar el timestamp Unix UTC oficial enviado por Meta (nunca el reloj local) + Safety Buffer 23h 50m
        $metaTs = isset($message['timestamp']) && is_numeric($message['timestamp']) ? (int) $message['timestamp'] : null;
        $metaTimeUtc = $metaTs ? Carbon::createFromTimestampUTC($metaTs) : Carbon::now('UTC');
        $safeWindowExpiry = OfferWindowGuardService::safeExpiryFromMetaTimestamp($metaTs);

        $conv = WhatsappConversation::firstOrCreate(
            ['whatsapp_channel_id' => $channel->id, 'contact_phone' => $from],
            [
                'company_id' => $channel->company_id,
                'contact_name' => $contactName ?: $from,
                'last_message_preview' => mb_substr($body, 0, 140),
                'last_message_at' => $metaTimeUtc,
                'first_inbound_at' => $metaTimeUtc,
                'last_inbound_at' => $metaTimeUtc,
                'window_24h_expires_at' => $safeWindowExpiry,
                'status' => 'open',
            ]
        );
        $conv->contact_name = $contactName ?: $conv->contact_name;
        $conv->last_message_preview = mb_substr($body, 0, 140);
        $conv->last_message_at = $metaTimeUtc;
        $conv->last_inbound_at = $metaTimeUtc;
        if (!$conv->first_inbound_at) {
            $conv->first_inbound_at = $metaTimeUtc;
        }
        $conv->window_24h_expires_at = $safeWindowExpiry;
        $conv->status = 'open';
        $conv->unread_count = ($conv->unread_count ?? 0) + 1;
        $conv->messages_inbound_count = ($conv->messages_inbound_count ?? 0) + 1;
        $conv->save();

        WhatsappMessage::firstOrCreate(
            ['wamid' => $message['id']],
            [
                'company_id' => $channel->company_id,
                'whatsapp_conversation_id' => $conv->id,
                'direction' => 'inbound',
                'is_private_note' => false,
                'type' => $type,
                'body' => $body,
                'media_r2_key' => $mediaKey,
                'media_mime' => $mediaMime,
                'media_size_bytes' => $mediaSize,
                'delivery_status' => 'received',
                'sent_at' => $metaTimeUtc,
            ]
        );

        WhatsappUsageRecord::recordUsage($channel->company_id, $channel->id, 'inbound', 'service', $message['id']);
    }

    private function handleCoexistenceEchoes(?string $wabaId, array $value): void
    {
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;
        foreach ($value['message_echoes'] ?? [] as $echo) {
            $wamid = $echo['id'] ?? ('echo_' . md5(json_encode($echo)));
            WhatsappWebhookEvent::firstOrCreate(
                ['wamid' => $wamid],
                [
                    'waba_id' => $wabaId,
                    'phone_number_id' => $phoneNumberId,
                    'field' => 'smb_message_echoes',
                    'event_type' => 'coexistence_echo',
                    'from_number' => $echo['to'] ?? null,
                    'status' => 'synced',
                    'payload' => $echo,
                    'processed_at' => now(),
                ]
            );
        }
    }

    private function handleCoexistenceStateSync(?string $wabaId, array $value): void
    {
        Log::info('Coexistencia: smb_app_state_sync recibido', ['waba_id' => $wabaId]);
    }

    private function handleCoexistenceHistory(?string $wabaId, array $value): void
    {
        Log::info('Coexistencia: history sync recibido', ['waba_id' => $wabaId]);
    }
}
