<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('ruc_tax_id', 64)->nullable();
            $table->string('domain', 255)->nullable();
            $table->string('privacy_url', 255)->nullable();
            $table->string('terms_url', 255)->nullable();
            $table->string('ssl_status', 32)->default('pending'); // valid | invalid | pending
            $table->timestamp('ssl_expires_at')->nullable();
            $table->boolean('business_verified')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('company_meta_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->string('app_id', 64)->nullable();
            $table->text('app_secret')->nullable(); // AES-256-CBC encrypted cast
            $table->string('config_id', 64)->nullable();
            $table->text('webhook_verify_token')->nullable(); // AES-256-CBC encrypted cast
            $table->string('graph_version', 16)->default('v21.0');
            $table->string('default_connection_type', 24)->default('cloud_api'); // cloud_api | coexistence
            $table->unsignedSmallInteger('http_timeout_seconds')->default(15);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained('companies')->nullOnDelete();
            $table->string('role', 32)->default('admin')->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropColumn('role');
        });
        Schema::dropIfExists('company_meta_configs');
        Schema::dropIfExists('companies');
    }
};
