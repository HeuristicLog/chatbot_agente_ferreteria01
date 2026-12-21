<?php

use App\Http\Controllers\Meta\AnalyticsSlaController;
use App\Http\Controllers\Meta\AuthController;
use App\Http\Controllers\Meta\CompanyConfigController;
use App\Http\Controllers\Meta\FavoriteOrderController;
use App\Http\Controllers\Meta\InboxController;
use App\Http\Controllers\Meta\MessagingController;
use App\Http\Controllers\Meta\OfferController;
use App\Http\Controllers\Meta\OnboardingController;
use App\Http\Controllers\Meta\TagController;
use App\Http\Controllers\Meta\TemplateController;
use App\Http\Controllers\Meta\UsageController;
use App\Http\Controllers\Meta\WebhookController;
use App\Http\Middleware\VerifyMetaWebhookSignature;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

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

// 2. Webhook Global de Meta (Verify Token + HMAC-SHA256)
Route::prefix('meta')->group(function () {
    Route::get('/webhook', [WebhookController::class, 'verify']);
    Route::post('/webhook', [WebhookController::class, 'receive'])
        ->middleware(VerifyMetaWebhookSignature::class);
});

// 3. Rutas Privadas Multi-Empresa (Sanctum + Rate Limit 120/min)
Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::prefix('meta')->group(function () {
        // Configuración por empresa + SSL Anti-SSRF
        Route::get('/config', [CompanyConfigController::class, 'show']);
        Route::put('/config', [CompanyConfigController::class, 'update']);
        Route::post('/config/check-ssl', [CompanyConfigController::class, 'checkSsl']);

        // Canales (Cloud API + Coexistencia)
        Route::get('/channels', [OnboardingController::class, 'channels']);
        Route::post('/onboarding/complete', [OnboardingController::class, 'completeEmbeddedSignup']);
        Route::post('/channels/manual', [OnboardingController::class, 'upsertManualChannel']);

        // CRUD Plantillas
        Route::get('/templates', [TemplateController::class, 'index']);
        Route::post('/templates', [TemplateController::class, 'store']);
        Route::put('/templates/{id}', [TemplateController::class, 'update']);
        Route::delete('/templates/{id}', [TemplateController::class, 'destroy']);
        Route::post('/templates/{id}/publish', [TemplateController::class, 'publish']);
        Route::post('/templates/sync', [TemplateController::class, 'syncFromMeta']);

        // Bandeja Chatwoot (PostgreSQL + Cloudflare R2 + Notas privadas + SLA al segundo)
        Route::get('/inbox/conversations', [InboxController::class, 'conversations']);
        Route::post('/inbox/start', [InboxController::class, 'startConversation']);
        Route::get('/inbox/conversations/{id}/messages', [InboxController::class, 'messages']);
        Route::patch('/inbox/conversations/{id}', [InboxController::class, 'updateConversation']);
        Route::post('/inbox/conversations/{id}/reply', [InboxController::class, 'reply']);

        // Etiquetas Globales y Personales (Polimórfica `taggables`)
        Route::get('/tags', [TagController::class, 'index']);
        Route::post('/tags', [TagController::class, 'store']);
        Route::delete('/tags/{id}', [TagController::class, 'destroy']);
        Route::post('/tags/toggle', [TagController::class, 'toggleAttach']);

        // Favoritos por Usuario (`user_favorites`) + Ordenamiento LexoRank (`user_item_orders`)
        Route::post('/favorites/toggle', [FavoriteOrderController::class, 'toggleFavorite']);
        Route::post('/order/move', [FavoriteOrderController::class, 'reorder']);

        // Analítica SLA al segundo + Políticas SLA + Agentes + Auditoría Forense + Preguntas WhatsApp
        Route::get('/analytics/sla', [AnalyticsSlaController::class, 'summary']);
        Route::post('/analytics/sla/policies', [AnalyticsSlaController::class, 'storePolicy']);
        Route::get('/analytics/questions', [AnalyticsSlaController::class, 'questions']);
        Route::get('/analytics/questions/export', [AnalyticsSlaController::class, 'exportQuestionsCsv']);
        Route::get('/agents', [AnalyticsSlaController::class, 'agents']);

        // Optimización de Ofertas en Ventana Segura 23h 50m (Cost-Guard anti $0.0740)
        Route::get('/offers/eligible', [OfferController::class, 'eligible']);
        Route::get('/offers/check/{conversationId}', [OfferController::class, 'check']);
        Route::post('/offers/send', [OfferController::class, 'send']);

        // Consumo y Costos + Monitor
        Route::get('/usage', [UsageController::class, 'summary']);
        Route::post('/messages/text', [MessagingController::class, 'sendText']);
        Route::post('/messages/template', [MessagingController::class, 'sendTemplate']);
        Route::get('/monitor', [MessagingController::class, 'monitor']);
        Route::post('/monitor/simulate-error', [MessagingController::class, 'simulateError']);
    });
});
