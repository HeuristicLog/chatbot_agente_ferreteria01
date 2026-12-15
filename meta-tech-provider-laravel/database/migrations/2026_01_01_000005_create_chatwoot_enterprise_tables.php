<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 1. Políticas de SLA (Service Level Agreement) por empresa
        Schema::create('sla_policies', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('priority', 24)->default('normal'); // low | normal | high | urgent
            $table->unsignedInteger('first_response_target_seconds')->default(300);   // 5 min
            $table->unsignedInteger('next_response_target_seconds')->default(600);    // 10 min
            $table->unsignedInteger('resolution_target_seconds')->default(3600);      // 1 hora
            $table->boolean('is_default')->default(false);
            $table->timestamps(3);

            $table->index(['company_id', 'priority']);
        });

        // 2. Mejorar `whatsapp_conversations` con UID, asignación, prioridad, LexoRank y campos SLA al segundo
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->uuid('uid')->nullable()->unique()->after('id');
            $table->foreignId('assigned_user_id')->nullable()->after('whatsapp_channel_id')->constrained('users')->nullOnDelete();
            $table->foreignId('sla_policy_id')->nullable()->after('assigned_user_id')->constrained('sla_policies')->nullOnDelete();
            $table->string('priority', 24)->default('normal')->after('status')->index(); // low | normal | high | urgent
            $table->string('lexo_rank', 64)->default('0|hzzzzz:')->after('priority')->index();

            // Campos SLA precisos (fecha, hora, minuto, segundo y milisegundo)
            $table->timestamp('first_inbound_at', 3)->nullable();
            $table->timestamp('first_response_at', 3)->nullable();
            $table->unsignedInteger('first_response_time_seconds')->nullable();
            $table->timestamp('last_inbound_at', 3)->nullable();
            $table->timestamp('last_outbound_at', 3)->nullable();
            $table->unsignedInteger('avg_response_time_seconds')->nullable();
            $table->timestamp('resolved_at', 3)->nullable();
            $table->unsignedInteger('resolution_time_seconds')->nullable();
            $table->unsignedInteger('reopen_count')->default(0);
            $table->unsignedInteger('messages_inbound_count')->default(0);
            $table->unsignedInteger('messages_outbound_count')->default(0);
            $table->boolean('sla_first_response_breached')->default(false)->index();
            $table->boolean('sla_resolution_breached')->default(false);
            $table->string('sla_status', 24)->default('ok')->index(); // ok | warning | breached
        });

        // 3. Mejorar `whatsapp_messages` con UID, agente, notas privadas estilo Chatwoot y tiempos exactos
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->uuid('uid')->nullable()->unique()->after('id');
            $table->foreignId('sender_user_id')->nullable()->after('whatsapp_conversation_id')->constrained('users')->nullOnDelete();
            $table->boolean('is_private_note')->default(false)->after('direction')->index();
            $table->unsignedInteger('media_duration_seconds')->nullable()->after('media_size_bytes');
            $table->unsignedInteger('response_time_seconds')->nullable()->after('delivery_status');
            $table->timestamp('sent_at', 3)->nullable();
            $table->timestamp('delivered_at', 3)->nullable();
            $table->timestamp('read_at', 3)->nullable();
        });

        // 4. Agregar UID + LexoRank a `whatsapp_templates` y `whatsapp_channels`
        Schema::table('whatsapp_templates', function (Blueprint $table) {
            $table->uuid('uid')->nullable()->unique()->after('id');
            $table->string('lexo_rank', 64)->default('0|hzzzzz:')->after('status')->index();
        });

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->uuid('uid')->nullable()->unique()->after('id');
            $table->string('lexo_rank', 64)->default('0|hzzzzz:')->after('status')->index();
        });

        // 5. Tabla de Etiquetas (Globales de Empresa + Personales por Usuario)
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('scope', 16)->default('global')->index(); // global | personal
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('slug', 100);
            $table->string('color', 16)->default('#0D7A6F');
            $table->string('description', 200)->nullable();
            $table->string('lexo_rank', 64)->default('0|hzzzzz:')->index();
            $table->timestamps(3);

            $table->index(['company_id', 'scope', 'user_id']);
        });

        // Índices parciales en PostgreSQL para unicidad estricta de globales vs personales
        DB::statement("CREATE UNIQUE INDEX tags_global_unique ON tags (company_id, slug) WHERE scope = 'global'");
        DB::statement("CREATE UNIQUE INDEX tags_personal_unique ON tags (company_id, user_id, slug) WHERE scope = 'personal'");

        // 6. Tabla Polimórfica de Etiquetado (`taggables`)
        Schema::create('taggables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->string('taggable_type', 40); // conversation | template | channel
            $table->unsignedBigInteger('taggable_id');
            $table->foreignId('tagged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at', 3)->useCurrent();

            $table->unique(['tag_id', 'taggable_type', 'taggable_id']);
            $table->index(['company_id', 'taggable_type', 'taggable_id']);
        });

        // 7. Tabla Polimórfica de Favoritos por Usuario (`user_favorites`)
        Schema::create('user_favorites', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('favorable_type', 40); // conversation | template | channel
            $table->unsignedBigInteger('favorable_id');
            $table->string('lexo_rank', 64)->default('0|hzzzzz:')->index();
            $table->timestamp('pinned_at', 3)->useCurrent();
            $table->timestamps(3);

            $table->unique(['user_id', 'favorable_type', 'favorable_id']);
            $table->index(['user_id', 'favorable_type', 'lexo_rank']);
        });

        // 8. Tabla Polimórfica de Ordenamiento Personalizado LexoRank (`user_item_orders`)
        Schema::create('user_item_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('orderable_type', 40); // conversation | template | tag | channel | group
            $table->unsignedBigInteger('orderable_id');
            $table->string('group_key', 64)->default('default');
            $table->string('lexo_rank', 64);
            $table->timestamps(3);

            $table->index(['company_id', 'user_id', 'orderable_type', 'group_key', 'lexo_rank'], 'idx_uio_lookup');
        });
        DB::statement("CREATE UNIQUE INDEX uio_user_unique ON user_item_orders (company_id, user_id, orderable_type, orderable_id, group_key) WHERE user_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX uio_company_unique ON user_item_orders (company_id, orderable_type, orderable_id, group_key) WHERE user_id IS NULL");

        // 9. Eventos Granulares de Analítica SLA al Segundo (`sla_metrics_events`)
        Schema::create('sla_metrics_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('whatsapp_conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->foreignId('agent_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 32)->index(); // first_response | subsequent_response | resolution
            $table->timestamp('inbound_at', 3);
            $table->timestamp('responded_at', 3);
            $table->unsignedInteger('response_seconds');
            $table->unsignedInteger('target_seconds');
            $table->boolean('breached')->default(false)->index();
            $table->date('occurred_date')->index();
            $table->unsignedTinyInteger('occurred_hour');
            $table->timestamp('created_at', 3)->useCurrent();

            $table->index(['company_id', 'occurred_date', 'event_type']);
        });

        // 10. Auditoría Forense Completa (`audit_logs`)
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80)->index();
            $table->string('auditable_type', 60)->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->jsonb('old_values')->nullable();
            $table->jsonb('new_values')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('occurred_at', 3)->useCurrent()->index();

            $table->index(['company_id', 'occurred_at']);
            $table->index(['auditable_type', 'auditable_id']);
        });

        // Backfill de UUIDs para registros existentes
        foreach (['whatsapp_conversations', 'whatsapp_messages', 'whatsapp_templates', 'whatsapp_channels'] as $tbl) {
            DB::statement("UPDATE {$tbl} SET uid = gen_random_uuid() WHERE uid IS NULL");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('sla_metrics_events');
        Schema::dropIfExists('user_item_orders');
        Schema::dropIfExists('user_favorites');
        Schema::dropIfExists('taggables');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('sla_policies');
    }
};
