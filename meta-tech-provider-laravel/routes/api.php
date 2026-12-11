<?php

use App\Http\Controllers\Meta\AuthController;
use App\Http\Controllers\Meta\CompanyConfigController;
use App\Http\Controllers\Meta\InboxController;
use App\Http\Controllers\Meta\MessagingController;
use App\Http\Controllers\Meta\OnboardingController;
use App\Http\Controllers\Meta\TemplateController;
use App\Http\Controllers\Meta\UsageController;
use App\Http\Controllers\Meta\WebhookController;
use App\Http\Middleware\VerifyMetaWebhookSignature;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Meta Tech Provider SaaS API (Laravel + PostgreSQL Queues, SIN Redis)
|--------------------------------------------------------------------------
*/

Route::get('/health', fn () => ApiResponse::ok([
    'service' => 'meta-tech-provider-laravel',
    'queue_driver' => config('queue.default'),
    'redis_enabled' => false,
], 'Servicio operativo.'));

// 1. Autenticación Empresarial (Sanctum + Rate Limit estricto)
Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:15,1');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
});

// 2. Webhook Global de Meta (público, protegido con Verify Token + HMAC-SHA256)
Route::prefix('meta')->group(function () {
    Route::get('/webhook', [WebhookController::class, 'verify']);
    Route::post('/webhook', [WebhookController::class, 'receive'])
        ->middleware(VerifyMetaWebhookSignature::class);
});

// 3. Rutas Privadas Multi-Empresa (Requieren Bearer Token de Sanctum + Rate Limit 60/min)
Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::prefix('meta')->group(function () {
        // Configuración por empresa (secretos cifrados AES-256) + validador SSL Anti-SSRF
        Route::get('/config', [CompanyConfigController::class, 'show']);
        Route::put('/config', [CompanyConfigController::class, 'update']);
        Route::post('/config/check-ssl', [CompanyConfigController::class, 'checkSsl']);

        // Canales (Cloud API + Coexistencia) & Embedded Signup v4
        Route::get('/channels', [OnboardingController::class, 'channels']);
        Route::post('/onboarding/complete', [OnboardingController::class, 'completeEmbeddedSignup']);
        Route::post('/channels/manual', [OnboardingController::class, 'upsertManualChannel']);

        // CRUD Completo de Plantillas (Listar, Crear, Editar, Publicar, Eliminar, Sincronizar)
        Route::get('/templates', [TemplateController::class, 'index']);
        Route::post('/templates', [TemplateController::class, 'store']);
        Route::put('/templates/{id}', [TemplateController::class, 'update']);
        Route::delete('/templates/{id}', [TemplateController::class, 'destroy']);
        Route::post('/templates/{id}/publish', [TemplateController::class, 'publish']);
        Route::post('/templates/sync', [TemplateController::class, 'syncFromMeta']);

        // Bandeja de Entrada (Inbox PostgreSQL + Cloudflare R2)
        Route::get('/inbox/conversations', [InboxController::class, 'conversations']);
        Route::post('/inbox/start', [InboxController::class, 'startConversation']);
        Route::get('/inbox/conversations/{id}/messages', [InboxController::class, 'messages']);
        Route::post('/inbox/conversations/{id}/reply', [InboxController::class, 'reply']);

        // Consumo, Mensajes Gratis y Costos Estimados (Ecuador/LATAM)
        Route::get('/usage', [UsageController::class, 'summary']);

        // Mensajería directa + Monitor de Errores/Colas + Simulador de Wrapper
        Route::post('/messages/text', [MessagingController::class, 'sendText']);
        Route::post('/messages/template', [MessagingController::class, 'sendTemplate']);
        Route::get('/monitor', [MessagingController::class, 'monitor']);
        Route::post('/monitor/simulate-error', [MessagingController::class, 'simulateError']);
    });
});
