<?php

use App\Http\Controllers\Meta\AppReviewController;
use App\Http\Controllers\Meta\OnboardingController;
use App\Http\Controllers\Meta\WebhookController;
use App\Http\Middleware\VerifyMetaWebhookSignature;
use Illuminate\Support\Facades\Route;

// 1. Receptor de Webhooks Meta (GET verificacion + POST firmado con X-Hub-Signature-256)
Route::get('/meta/webhook', [WebhookController::class, 'verify']);
Route::post('/meta/webhook', [WebhookController::class, 'receive'])
    ->middleware(VerifyMetaWebhookSignature::class);

// 2. Onboarding Embedded Signup v4 (code + waba_id + phone_number_id)
Route::post('/meta/onboarding/complete', [OnboardingController::class, 'complete']);
Route::get('/meta/channels', [OnboardingController::class, 'channels']);

// 3. Modulos Obligatorios App Review (Mensajeria + Plantillas)
Route::post('/meta/messages/send', [AppReviewController::class, 'sendMessage']);
Route::get('/meta/messages', [AppReviewController::class, 'listMessages']);
Route::get('/meta/templates', [AppReviewController::class, 'listTemplates']);
Route::post('/meta/templates', [AppReviewController::class, 'createTemplate']);
