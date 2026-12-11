<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'service' => 'Meta Tech Provider SaaS API',
    'status' => 'ok',
    'frontend' => 'http://localhost:5175',
    'legal' => [
        'privacy_policy' => url('/politica-privacidad'),
        'data_deletion' => url('/eliminacion-datos'),
    ],
]));

// Páginas públicas obligatorias para Meta App Settings > Basic (200 OK sin login)
Route::get('/politica-privacidad', function () {
    $html = <<<'HTML'
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Política de Privacidad · Meta Tech Provider</title>
<style>body{font-family:system-ui,-apple-system,sans-serif;max-width:780px;margin:40px auto;padding:0 20px;line-height:1.6;color:#0f172a}h1{color:#0d7a6f}</style>
</head><body>
<h1>Política de Privacidad</h1>
<p><strong>Última actualización:</strong> 2026</p>
<p>Nuestra plataforma opera como Proveedor Tecnológico autorizado de WhatsApp Business API. Los datos tratados incluyen únicamente los identificadores de cuenta comercial (WABA ID, Phone Number ID), plantillas y mensajes necesarios para prestar el servicio de mensajería y soporte al cliente.</p>
<h2>Seguridad y Cifrado</h2>
<p>Todos los tokens de acceso y secretos de integración se almacenan cifrados en reposo mediante AES-256-CBC con autenticación HMAC-SHA256. Todas las comunicaciones se realizan exclusivamente sobre HTTPS/TLS y las firmas de webhooks se verifican mediante HMAC-SHA256.</p>
<h2>Contacto y Derechos</h2>
<p>Para solicitar acceso o eliminación de datos, consulta <a href="/eliminacion-datos">/eliminacion-datos</a> o escribe a privacidad@castor.ec.</p>
</body></html>
HTML;
    return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
});

Route::get('/eliminacion-datos', function () {
    $html = <<<'HTML'
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Eliminación de Datos · Meta Tech Provider</title>
<style>body{font-family:system-ui,-apple-system,sans-serif;max-width:780px;margin:40px auto;padding:0 20px;line-height:1.6;color:#0f172a}h1{color:#0d7a6f}</style>
</head><body>
<h1>Instrucciones de Eliminación de Datos de Usuario</h1>
<p>Si deseas revocar el acceso de tu cuenta de WhatsApp Business y eliminar todo el historial almacenado en nuestra plataforma:</p>
<ol>
  <li>Revoca los permisos de nuestra aplicación desde Meta Business Settings &gt; Integraciones de negocio.</li>
  <li>Envía una solicitud a <strong>privacidad@castor.ec</strong> indicando tu número comercial o WABA ID.</li>
  <li>Eliminaremos de forma permanente los tokens cifrados, conversaciones y archivos multimedia en Cloudflare R2 en un plazo máximo de 72 horas.</li>
</ol>
</body></html>
HTML;
    return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
});
