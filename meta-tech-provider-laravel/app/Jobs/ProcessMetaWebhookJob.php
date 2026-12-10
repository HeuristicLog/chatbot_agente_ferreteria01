<?php

namespace App\Jobs;

use App\Models\WhatsappWebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Worker de cola nativa de Laravel en PostgreSQL (SIN Redis).
 * Soporta tanto Cloud API (`messages`) como Coexistencia (`smb_message_echoes`, `smb_app_state_sync`, `history`).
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

    public function handle(): void
    {
        foreach ($this->payload['entry'] ?? [] as $entry) {
            $wabaId = $entry['id'] ?? null;

            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? 'unknown';
                $value = $change['value'] ?? [];

                match ($field) {
                    'messages' => $this->handleMessages($wabaId, $value),
                    'smb_message_echoes' => $this->handleCoexistenceEchoes($wabaId, $value),
                    'smb_app_state_sync' => $this->handleCoexistenceStateSync($wabaId, $value),
                    'history' => $this->handleCoexistenceHistory($wabaId, $value),
                    default => Log::info("Meta Webhook campo no manejado: {$field}", ['waba_id' => $wabaId]),
                };
            }
        }
    }

    private function handleMessages(?string $wabaId, array $value): void
    {
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

        foreach ($value['messages'] ?? [] as $message) {
            $wamid = $message['id'] ?? null;
            if (!$wamid) {
                continue;
            }

            // Idempotencia estricta por wamid en PostgreSQL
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

            if ($event->wasRecentlyCreated) {
                Log::info('Meta Webhook mensaje entrante procesado (cola PostgreSQL)', [
                    'wamid' => $wamid,
                    'from' => $message['from'] ?? null,
                    'phone_number_id' => $phoneNumberId,
                ]);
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
        }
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
