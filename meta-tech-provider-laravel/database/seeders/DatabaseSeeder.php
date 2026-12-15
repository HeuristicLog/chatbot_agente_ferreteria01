<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMetaConfig;
use App\Models\SlaMetricEvent;
use App\Models\SlaPolicy;
use App\Models\Tag;
use App\Models\Taggable;
use App\Models\User;
use App\Models\UserFavorite;
use App\Models\WhatsappChannel;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappUsageRecord;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(
            ['name' => 'Ferretería Castor S.A.'],
            [
                'ruc_tax_id' => '1790012345001',
                'domain' => 'usable-thorn-kabob.ngrok-free.dev',
                'privacy_url' => 'https://usable-thorn-kabob.ngrok-free.dev/politica-privacidad',
                'terms_url' => 'https://usable-thorn-kabob.ngrok-free.dev/terminos',
                'ssl_status' => 'valid',
                'business_verified' => true,
                'active' => true,
            ]
        );

        CompanyMetaConfig::firstOrCreate(
            ['company_id' => $company->id],
            [
                'app_id' => env('META_APP_ID', '1016274957359708'),
                'app_secret' => env('META_APP_SECRET', 'castor_app_secret_demo_2026'),
                'config_id' => env('META_CONFIG_ID', '123456789012345'),
                'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN', 'castor_tech_provider_verify_2026'),
                'graph_version' => env('META_GRAPH_VERSION', 'v21.0'),
                'default_connection_type' => 'cloud_api',
                'http_timeout_seconds' => (int) env('META_HTTP_TIMEOUT', 15),
            ]
        );

        $admin = User::firstOrCreate(
            ['email' => 'admin@castor.ec'],
            [
                'company_id' => $company->id,
                'name' => 'Kevin Armijos (Admin)',
                'role' => 'admin',
                'password' => Hash::make('Castor2026!'),
            ]
        );

        User::firstOrCreate(
            ['email' => 'asesor@castor.ec'],
            [
                'company_id' => $company->id,
                'name' => 'María López (Asesora)',
                'role' => 'agent',
                'password' => Hash::make('Castor2026!'),
            ]
        );

        // Política SLA por defecto (5 min primera respuesta, 1h resolución)
        $slaPolicy = SlaPolicy::firstOrCreate(
            ['company_id' => $company->id, 'name' => 'SLA Estándar Comercial'],
            [
                'priority' => 'normal',
                'first_response_target_seconds' => 300,
                'next_response_target_seconds' => 600,
                'resolution_target_seconds' => 3600,
                'is_default' => true,
            ]
        );

        // Etiquetas Globales + Personal
        $tagVip = Tag::firstOrCreate(
            ['company_id' => $company->id, 'scope' => 'global', 'slug' => 'cliente-vip'],
            ['name' => 'Cliente VIP', 'color' => '#0D7A6F', 'description' => 'Atención prioritaria', 'lexo_rank' => '0|hzzzzz:']
        );
        $tagCotiz = Tag::firstOrCreate(
            ['company_id' => $company->id, 'scope' => 'global', 'slug' => 'cotizacion'],
            ['name' => 'Cotización', 'color' => '#2563EB', 'description' => 'En proceso de cotizar', 'lexo_rank' => '0|i0000z:']
        );
        $tagPersonal = Tag::firstOrCreate(
            ['company_id' => $company->id, 'scope' => 'personal', 'user_id' => $admin->id, 'slug' => 'seguimiento-hoy'],
            ['name' => 'Seguimiento Hoy', 'color' => '#EA580C', 'description' => 'Etiqueta privada de Kevin', 'lexo_rank' => '0|hzzzzz:']
        );

        $seedToken = env('META_SEED_TEST_TOKEN');
        $channel = null;
        if ($seedToken) {
            $channel = WhatsappChannel::updateOrCreate(
                ['phone_number_id' => '1508804275641424'],
                [
                    'company_id' => $company->id,
                    'waba_id' => '1688392916133243',
                    'display_phone' => '+1 (555) 178-5001',
                    'business_name' => 'Ferretería Castor (Prueba Meta)',
                    'access_token' => $seedToken,
                    'connection_type' => 'cloud_api',
                    'mps_limit' => 80,
                    'status' => 'active',
                    'webhook_subscribed' => true,
                    'phone_registered' => true,
                ]
            );
        }

        if ($channel && WhatsappConversation::where('company_id', $company->id)->count() === 0) {
            $c1 = WhatsappConversation::create([
                'company_id' => $company->id,
                'whatsapp_channel_id' => $channel->id,
                'assigned_user_id' => $admin->id,
                'sla_policy_id' => $slaPolicy->id,
                'contact_phone' => '593984407038',
                'contact_name' => 'Kevin Armijos (Cliente)',
                'last_message_preview' => 'Hola, necesito cotizar 10 sacos de cemento y 2 taladros DeWalt.',
                'last_message_at' => now()->subMinutes(12),
                'first_inbound_at' => now()->subMinutes(14),
                'last_inbound_at' => now()->subMinutes(12),
                'first_response_at' => now()->subMinutes(13),
                'first_response_time_seconds' => 62,
                'avg_response_time_seconds' => 62,
                'messages_inbound_count' => 1,
                'messages_outbound_count' => 1,
                'sla_status' => 'ok',
                'window_24h_expires_at' => now()->addHours(23),
                'unread_count' => 1,
                'status' => 'open',
                'priority' => 'high',
                'lexo_rank' => '0|hzzzzz:',
            ]);

            WhatsappMessage::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $c1->id,
                'wamid' => 'wamid.demo_in_001',
                'direction' => 'inbound',
                'is_private_note' => false,
                'type' => 'text',
                'body' => 'Hola, necesito cotizar 10 sacos de cemento y 2 taladros DeWalt.',
                'delivery_status' => 'received',
                'sent_at' => now()->subMinutes(14),
            ]);

            WhatsappMessage::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $c1->id,
                'sender_user_id' => $admin->id,
                'direction' => 'outbound',
                'is_private_note' => true,
                'type' => 'text',
                'body' => 'Nota interna: Cliente frecuente de Constructora Armijos, aplicar 5% descuento.',
                'delivery_status' => 'internal',
                'sent_at' => now()->subMinutes(11),
            ]);

            $c2 = WhatsappConversation::create([
                'company_id' => $company->id,
                'whatsapp_channel_id' => $channel->id,
                'sla_policy_id' => $slaPolicy->id,
                'contact_phone' => '593987621657',
                'contact_name' => 'Carlos Méndez (Proveedor)',
                'last_message_preview' => '[Plantilla: notificacion_pedido_castor] Despacho confirmado',
                'last_message_at' => now()->subHours(30),
                'first_inbound_at' => now()->subHours(31),
                'last_inbound_at' => now()->subHours(31),
                'first_response_at' => now()->subHours(30),
                'first_response_time_seconds' => 420,
                'avg_response_time_seconds' => 420,
                'sla_first_response_breached' => true,
                'sla_status' => 'breached',
                'window_24h_expires_at' => now()->subHours(6),
                'unread_count' => 0,
                'status' => 'pending',
                'priority' => 'normal',
                'lexo_rank' => '0|i0000z:',
            ]);

            WhatsappMessage::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $c2->id,
                'wamid' => 'wamid.demo_out_002',
                'sender_user_id' => $admin->id,
                'direction' => 'outbound',
                'is_private_note' => false,
                'type' => 'template',
                'template_name' => 'notificacion_pedido_castor',
                'body' => '[Plantilla: notificacion_pedido_castor] Despacho confirmado',
                'delivery_status' => 'read',
                'response_time_seconds' => 420,
                'sent_at' => now()->subHours(30),
            ]);

            // Etiquetar polimórficamente y fijar favorito personal de Admin
            Taggable::firstOrCreate(['company_id' => $company->id, 'tag_id' => $tagVip->id, 'taggable_type' => 'conversation', 'taggable_id' => $c1->id], ['tagged_by_user_id' => $admin->id]);
            Taggable::firstOrCreate(['company_id' => $company->id, 'tag_id' => $tagPersonal->id, 'taggable_type' => 'conversation', 'taggable_id' => $c1->id], ['tagged_by_user_id' => $admin->id]);
            Taggable::firstOrCreate(['company_id' => $company->id, 'tag_id' => $tagCotiz->id, 'taggable_type' => 'conversation', 'taggable_id' => $c2->id], ['tagged_by_user_id' => $admin->id]);

            UserFavorite::firstOrCreate(
                ['user_id' => $admin->id, 'favorable_type' => 'conversation', 'favorable_id' => $c1->id],
                ['company_id' => $company->id, 'lexo_rank' => '0|hzzzzz:', 'pinned_at' => now()]
            );

            // Eventos SLA y Auditoría iniciales
            SlaMetricEvent::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $c1->id,
                'agent_user_id' => $admin->id,
                'event_type' => 'first_response',
                'inbound_at' => now()->subMinutes(14),
                'responded_at' => now()->subMinutes(13),
                'response_seconds' => 62,
                'target_seconds' => 300,
                'breached' => false,
                'occurred_date' => now()->toDateString(),
                'occurred_hour' => (int) now()->format('G'),
            ]);

            SlaMetricEvent::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $c2->id,
                'agent_user_id' => $admin->id,
                'event_type' => 'first_response',
                'inbound_at' => now()->subHours(31),
                'responded_at' => now()->subHours(30),
                'response_seconds' => 420,
                'target_seconds' => 300,
                'breached' => true,
                'occurred_date' => now()->subDay()->toDateString(),
                'occurred_hour' => (int) now()->subHours(30)->format('G'),
            ]);

            AuditLog::create([
                'company_id' => $company->id,
                'user_id' => $admin->id,
                'action' => 'system.seeded_enterprise_schema',
                'auditable_type' => 'company',
                'auditable_id' => $company->id,
                'new_values' => ['sla_policy' => $slaPolicy->name, 'tags' => 3],
                'ip_address' => '127.0.0.1',
                'occurred_at' => now(),
            ]);

            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'inbound', 'service', 'wamid.demo_in_001');
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', 'service', 'wamid.demo_srv_001');
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', 'utility', 'wamid.demo_out_002');
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', 'marketing', 'wamid.demo_mkt_003');
        }
    }
}
