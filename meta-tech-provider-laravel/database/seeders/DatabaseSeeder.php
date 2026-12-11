<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CompanyMetaConfig;
use App\Models\User;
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

        User::firstOrCreate(
            ['email' => 'admin@castor.ec'],
            [
                'company_id' => $company->id,
                'name' => 'Kevin Armijos (Admin)',
                'role' => 'admin',
                'password' => Hash::make('Castor2026!'),
            ]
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

        // Conversaciones y métricas iniciales para demostrar Bandeja de Entrada y Costos
        if ($channel && WhatsappConversation::where('company_id', $company->id)->count() === 0) {
            $c1 = WhatsappConversation::create([
                'company_id' => $company->id,
                'whatsapp_channel_id' => $channel->id,
                'contact_phone' => '593984407038',
                'contact_name' => 'Kevin Armijos (Cliente)',
                'last_message_preview' => 'Hola, necesito cotizar 10 sacos de cemento y 2 taladros DeWalt.',
                'last_message_at' => now()->subMinutes(12),
                'window_24h_expires_at' => now()->addHours(23),
                'unread_count' => 1,
                'status' => 'open',
            ]);

            WhatsappMessage::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $c1->id,
                'wamid' => 'wamid.demo_in_001',
                'direction' => 'inbound',
                'type' => 'text',
                'body' => 'Hola, necesito cotizar 10 sacos de cemento y 2 taladros DeWalt.',
                'delivery_status' => 'received',
            ]);

            $c2 = WhatsappConversation::create([
                'company_id' => $company->id,
                'whatsapp_channel_id' => $channel->id,
                'contact_phone' => '593987621657',
                'contact_name' => 'Carlos Méndez (Proveedor)',
                'last_message_preview' => '[Plantilla: notificacion_pedido_castor] Despacho confirmado',
                'last_message_at' => now()->subHours(30),
                'window_24h_expires_at' => now()->subHours(6), // Ventana cerrada -> requiere plantilla
                'unread_count' => 0,
                'status' => 'open',
            ]);

            WhatsappMessage::create([
                'company_id' => $company->id,
                'whatsapp_conversation_id' => $c2->id,
                'wamid' => 'wamid.demo_out_002',
                'direction' => 'outbound',
                'type' => 'template',
                'template_name' => 'notificacion_pedido_castor',
                'body' => '[Plantilla: notificacion_pedido_castor] Despacho confirmado',
                'delivery_status' => 'read',
            ]);

            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'inbound', 'service', 'wamid.demo_in_001');
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', 'service', 'wamid.demo_srv_001');
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', 'utility', 'wamid.demo_out_002');
            WhatsappUsageRecord::recordUsage($company->id, $channel->id, 'outbound', 'marketing', 'wamid.demo_mkt_003');
        }
    }
}
