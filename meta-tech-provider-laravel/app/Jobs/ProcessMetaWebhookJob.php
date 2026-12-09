<?php

namespace App\Jobs;

use App\Models\WhatsappWebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessMetaWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public array $payload)
    {
        $this->onQueue('meta-webhooks');
    }

    /**
     * Dispatcher por change.field preparado para Coexistencia sin refactorizar.
     */
    public function handle(): void
    {
        foreach ($this->payload['entry'] ?? [] as $entry) {
            $wabaId = $entry['id'] ?? null;

            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? 'unknown';
                $value = $change['value'] ?? [];

                match ($field) {
                    'messages'           => $this->handleMessagesField($wabaId, $value),
                    // Hooks listos para Fase 2 (Coexistencia):
                    'smb_message_echoes' => $this->handleFutureCoexistenceField('smb_message_echoes', $wabaId, $value),
                    'smb_app_state_sync' => $this->handleFutureCoexistenceField('smb_app_state_sync', $wabaId, $value),
                    'history'            => $this->handleFutureCoexistenceField('history', $wabaId, $value),
                    'account_update'     => Log::info('Meta account_update recibido', ['waba_id' => $wabaId, 'value' => $value]),
                    default              => Log::debug("Campo webhook no manejado: {$field}", ['waba_id' => $wabaId]),
                };
            }
        }
    }

    private function handleMessagesField(?string $wabaId, array $value): void
    {
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

        // 1. Mensajes entrantes con idempotencia estricta por wamid
        foreach ($value['messages'] ?? [] as $msg) {
            $wamid = $msg['id'] ?? null;
            if ($wamid && WhatsappWebhookEvent::where('wamid', $wamid)->exists()) {
                Log::info("Evento duplicado ignorado por idempotencia: {$wamid}");
                continue;
            }

            $body = $msg['text']['body']
                ?? $msg['button']['text']
                ?? $msg['interactive']['button_reply']['title']
                ?? $msg['interactive']['list_reply']['title']
                ?? ('[' . ($msg['type'] ?? 'media') . ']');

            WhatsappWebhookEvent::create([
                'wamid'           => $wamid,
                'waba_id'         => $wabaId,
                'phone_number_id' => $phoneNumberId,
                'field'           => 'messages',
                'direction'       => 'inbound',
                'contact_phone'   => $msg['from'] ?? null,
                'message_body'    => $body,
                'delivery_status' => 'received',
                'raw_payload'     => $msg,
            ]);
        }

        // 2. Actualizaciones de estado (sent, delivered, read, failed)
        foreach ($value['statuses'] ?? [] as $st) {
            $wamid = $st['id'] ?? null;
            $status = $st['status'] ?? null;
            if (!$wamid || !$status) {
                continue;
            }

            $existing = WhatsappWebhookEvent::where('wamid', $wamid)->first();
            if ($existing) {
                $existing->update(['delivery_status' => $status]);
            } else {
                WhatsappWebhookEvent::create([
                    'wamid'           => $wamid,
                    'waba_id'         => $wabaId,
                    'phone_number_id' => $phoneNumberId,
                    'field'           => 'messages',
                    'direction'       => 'status',
                    'contact_phone'   => $st['recipient_id'] ?? null,
                    'delivery_status' => $status,
                    'raw_payload'     => $st,
                ]);
            }
        }
    }

    private function handleFutureCoexistenceField(string $field, ?string $wabaId, array $value): void
    {
        Log::info("Evento de Coexistencia ({$field}) recibido — handler preparado para Fase 2", [
            'waba_id' => $wabaId,
            'keys'    => array_keys($value),
        ]);
    }
}
