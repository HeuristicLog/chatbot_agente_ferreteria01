<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('whatsapp_channel_id')->constrained('whatsapp_channels')->cascadeOnDelete();
            $table->string('meta_template_id', 80)->nullable()->index();
            $table->string('name', 128);
            $table->string('category', 32)->default('UTILITY'); // UTILITY | MARKETING | AUTHENTICATION
            $table->string('language', 16)->default('es');
            $table->json('components_json');
            $table->string('status', 32)->default('DRAFT'); // DRAFT | PENDING | APPROVED | REJECTED | PAUSED
            $table->text('rejection_reason')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_channel_id', 'name', 'language']);
        });

        Schema::create('whatsapp_api_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->foreignId('whatsapp_channel_id')->nullable()->constrained('whatsapp_channels')->nullOnDelete();
            $table->string('action', 64)->index();
            $table->string('endpoint', 255);
            $table->unsignedSmallInteger('http_status')->default(0);
            $table->boolean('success')->default(false)->index();
            $table->string('error_code', 64)->nullable();
            $table->string('error_source', 32)->nullable(); // meta | meta_timeout | network | ssl | server | validation | auth
            $table->string('meta_raw_code', 32)->nullable();
            $table->text('message')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->json('payload_summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_api_logs');
        Schema::dropIfExists('whatsapp_templates');
    }
};
