<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_webhook_events', function (Blueprint $table) {
            $table->id();
            // Clave unica de idempotencia (evita procesar mensajes duplicados de Meta)
            $table->string('wamid', 150)->nullable()->unique();
            $table->string('waba_id', 64)->nullable()->index();
            $table->string('phone_number_id', 64)->nullable()->index();
            $table->string('field', 60)->default('messages')->index();
            $table->string('direction', 20)->default('inbound'); // inbound | outbound | status
            $table->string('contact_phone', 40)->nullable()->index();
            $table->text('message_body')->nullable();
            $table->string('delivery_status', 30)->nullable(); // sent | delivered | read | failed
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_webhook_events');
    }
};
