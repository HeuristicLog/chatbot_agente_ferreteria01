# 🚀 Módulo Independiente: Meta Tech Provider (Laravel 11)

Módulo desacoplado en **Laravel 11 + PHP 8.3 + Redis + PostgreSQL**, listo para aprobar el **App Review** de Meta (`whatsapp_business_messaging` y `whatsapp_business_management`), operar como **Tech Provider** en producción y activar **Coexistencia** en Fase 2 sin refactorizar.

---

## 📂 Estructura Creada

```text
meta-tech-provider-laravel/
├── composer.json
├── Dockerfile & docker-compose.yml                # App + Queue Worker Redis + PostgreSQL + Redis
├── .env.example                                   # Variables META_APP_ID, META_APP_SECRET, META_CONFIG_ID
├── config/meta.php                                # Configuración Graph API y límites (80 mps / 20 mps)
├── database/migrations/
│   ├── 2026_01_01_000001_create_whatsapp_channels_table.php       # Incluye connection_type (cloud_api|coexistence)
│   └── 2026_01_01_000002_create_whatsapp_webhook_events_table.php # Idempotencia por wamid unique
├── app/
│   ├── Models/WhatsappChannel.php                 # Cast 'encrypted' (AES-256) en access_token
│   ├── Models/WhatsappWebhookEvent.php
│   ├── Http/Middleware/VerifyMetaWebhookSignature.php # Valida X-Hub-Signature-256 (hash_hmac + hash_equals)
│   ├── Services/MetaGraphService.php              # OAuth, subscribed_apps, register, messages (RateLimiter), templates
│   ├── Jobs/ProcessMetaWebhookJob.php             # Cola Redis (< 5s) + Dispatcher match($field) listo para Coexistencia
│   └── Http/Controllers/Meta/
│       ├── OnboardingController.php               # POST /api/meta/onboarding/complete
│       ├── WebhookController.php                  # GET & POST /api/meta/webhook
│       └── AppReviewController.php                # Mensajería (Video 1) + Plantillas (Video 2)
├── routes/
│   ├── api.php
│   └── web.php
└── resources/views/meta/
    ├── embedded-signup.blade.php                  # Embedded Signup v4 (FB JS SDK + postMessage WA_EMBEDDED_SIGNUP)
    └── app-review.blade.php                       # Panel funcional para grabar Video 1 y Video 2 del App Review
```

---

## 🛠️ Cómo Levantarlo e Integrarlo a una App Laravel Existente

### Opción A — Integrarlo dentro de tu proyecto Laravel principal
Copia directamente las carpetas `config/meta.php`, `database/migrations/`, `app/` y `resources/views/meta/` dentro de tu proyecto Laravel, registra las rutas de `routes/api.php` y `routes/web.php`, agrega las variables `META_*` a tu `.env` y ejecuta:
```bash
php artisan migrate
php artisan queue:work redis --queue=meta-webhooks,default
```

### Opción B — Probarlo de forma independiente con Docker
```powershell
cd meta-tech-provider-laravel
copy .env.example .env
# Completa META_APP_ID, META_APP_SECRET y META_CONFIG_ID en .env
docker compose up -d --build
```
Luego abre:
* **Embedded Signup v4:** `https://tu-dominio/meta/onboarding`
* **Panel App Review (Videos 1 y 2):** `https://tu-dominio/meta/panel`
* **Webhook Meta:** `https://tu-dominio/api/meta/webhook`
