<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('whatsapp_channel_id')->constrained('whatsapp_channels')->cascadeOnDelete();
            $table->string('contact_phone', 32);
            $table->string('contact_name', 160)->nullable();
            $table->text('last_message_preview')->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            // Ventana oficial de 24h de Meta (si > now(), texto libre permitido; si venció, requiere plantilla)
            $table->timestamp('window_24h_expires_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('status', 24)->default('open'); // open | resolved
            $table->timestamps();

            $table->unique(['whatsapp_channel_id', 'contact_phone']);
            $table->index(['company_id', 'last_message_at']);
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('whatsapp_conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->string('wamid', 128)->nullable()->unique();
            $table->string('direction', 16)->index(); // inbound | outbound
            $table->string('type', 24)->default('text'); // text | template | image | audio | video | document
            $table->text('body')->nullable();
            $table->string('template_name', 128)->nullable();
            // Almacenamiento multimedia en Cloudflare R2 (Zero-Egress)
            $table->string('media_r2_key', 255)->nullable();
            $table->string('media_mime', 100)->nullable();
            $table->unsignedBigInteger('media_size_bytes')->nullable();
            $table->string('delivery_status', 24)->default('sent'); // queued | sent | delivered | read | failed | received
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->index(['whatsapp_conversation_id', 'created_at']);
        });

        Schema::create('whatsapp_usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('whatsapp_channel_id')->nullable()->constrained('whatsapp_channels')->nullOnDelete();
            $table->string('billing_month', 7)->index(); // YYYY-MM
            $table->string('direction', 16); // inbound | outbound
            $table->string('category', 24)->index(); // service | utility | marketing | authentication
            $table->boolean('is_free')->default(false);
            $table->decimal('estimated_cost_usd', 10, 6)->default(0);
            $table->string('wamid', 128)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'billing_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_usage_records');
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_conversations');
    }
};
