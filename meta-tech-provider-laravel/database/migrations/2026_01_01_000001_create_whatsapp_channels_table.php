<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_channels', function (Blueprint $table) {
            $table->id();
            $table->string('waba_id', 64)->index();
            $table->string('phone_number_id', 64)->unique();
            $table->string('display_phone', 40)->nullable();
            $table->string('business_name', 150)->nullable();
            // Almacenado cifrado con AES-256-CBC (cast 'encrypted' de Laravel)
            $table->text('access_token');
            // Preparado para Coexistencia sin refactorizar: 'cloud_api' | 'coexistence'
            $table->string('connection_type', 20)->default('cloud_api')->index();
            $table->string('status', 30)->default('active');
            $table->boolean('webhook_subscribed')->default(false);
            $table->boolean('phone_registered')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_channels');
    }
};
