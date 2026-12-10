<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('whatsapp_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->string('waba_id', 64)->index();
            $table->string('phone_number_id', 64)->unique();
            $table->string('display_phone', 32)->nullable();
            $table->string('business_name', 160)->nullable();
            // Token SIEMPRE cifrado en reposo con AES-256-CBC + HMAC (Laravel encrypted cast)
            $table->text('access_token');
            // Soporte dual: 'cloud_api' (hasta 80-1000 mps) | 'coexistence' (WhatsApp Business App + API, 20 mps)
            $table->string('connection_type', 24)->default('cloud_api')->index();
            $table->unsignedSmallInteger('mps_limit')->default(80);
            $table->string('status', 32)->default('active');
            $table->boolean('webhook_subscribed')->default(false);
            $table->boolean('phone_registered')->default(false);
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_channels');
    }
};
