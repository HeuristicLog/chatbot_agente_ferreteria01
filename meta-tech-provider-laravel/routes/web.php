<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'service' => 'Octimel · Meta Tech Provider SaaS (Heuristiclog)',
    'status' => 'ok',
    'frontend' => 'http://localhost:5175',
    'legal' => [
        'privacy_policy' => url('/politica-privacidad'),
        'terms_of_service' => url('/terminos-de-servicio'),
        'data_deletion' => url('/eliminacion-datos'),
    ],
]));

$renderLegalPage = static function (string $title, string $bodyHtml) {
    $html = <<<HTML
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{$title} · Octimel (Heuristiclog)</title>
  <style>
    body{font-family:Inter,system-ui,-apple-system,sans-serif;max-width:820px;margin:40px auto;padding:0 20px 60px;line-height:1.65;color:#0f172a;background:#f8fafc}
    main{background:#fff;padding:36px;border-radius:16px;border:1px solid #e2e8f0;box-shadow:0 4px 16px rgba(15,23,42,.05)}
    h1{color:#0d7a6f;margin-top:0}
    h2{color:#0f172a;margin-top:28px;font-size:1.15rem}
    nav{margin-bottom:20px;font-size:.9rem}
    nav a{color:#0d7a6f;margin-right:16px;text-decoration:none;font-weight:600}
    footer{margin-top:32px;padding-top:16px;border-top:1px solid #e2e8f0;font-size:.85rem;color:#475569}
  </style>
</head>
<body>
  <nav>
    <a href="/politica-privacidad">Política de Privacidad</a>
    <a href="/terminos-de-servicio">Términos de Servicio</a>
    <a href="/eliminacion-datos">Eliminación de Datos</a>
  </nav>
  <main>
    {$bodyHtml}
    <footer>
      <strong>Octimel</strong> — Plataforma SaaS operada por <strong>Heuristiclog</strong> · Contacto: <a href="mailto:privacidad@heuristiclog.com">privacidad@heuristiclog.com</a>
    </footer>
  </main>
</body>
</html>
HTML;
    return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
};

// 1. Política de Privacidad (Obligatoria Meta App Settings > Basic)
Route::get('/politica-privacidad', function () use ($renderLegalPage) {
    return $renderLegalPage('Política de Privacidad', <<<'HTML'
<h1>Política de Privacidad — Octimel (Heuristiclog)</h1>
<p><strong>Última actualización:</strong> 2026</p>
<p><strong>Heuristiclog</strong>, operador de la plataforma SaaS <strong>Octimel</strong>, actúa como Proveedor Tecnológico (<em>Meta Tech Provider</em>) para la integración empresarial con <strong>WhatsApp Business Platform (Cloud API y Coexistencia)</strong>.</p>
<h2>1. Datos que recopilamos y procesamos</h2>
<ul>
  <li>Identificadores técnicos de cuentas comerciales conectadas por el cliente: <code>WABA ID</code>, <code>Phone Number ID</code> y tokens OAuth autorizados mediante Embedded Signup.</li>
  <li>Mensajes de texto, metadatos de entrega, plantillas de WhatsApp y archivos multimedia gestionados dentro de la bandeja omnicanal del cliente.</li>
  <li>Registros de auditoría técnica, métricas de SLA y seguridad (dirección IP, fecha y hora de acciones administrativas).</li>
</ul>
<h2>2. Seguridad y Cifrado</h2>
<ul>
  <li>Todos los tokens de acceso y secretos de integración se cifran en reposo mediante <strong>AES-256-CBC con autenticación HMAC-SHA256</strong>.</li>
  <li>Todas las comunicaciones utilizan exclusivamente <strong>HTTPS/TLS</strong> y las solicitudes de Webhooks se validan criptográficamente con <code>X-Hub-Signature-256</code>.</li>
  <li>Aislamiento estricto multi-empresa (<em>Multi-Tenant</em>): ninguna empresa tiene acceso a los datos, plantillas o conversaciones de otra.</li>
</ul>
<h2>3. No venta de datos y cumplimiento Meta</h2>
<p>Heuristiclog nunca vende, alquila ni comparte datos de conversaciones de WhatsApp con terceros para fines publicitarios. El procesamiento se limita estrictamente a la prestación del servicio contratado por la empresa cliente.</p>
<h2>4. Derechos y Eliminación de Datos</h2>
<p>Cualquier usuario o empresa puede solicitar acceso, rectificación o eliminación definitiva siguiendo las instrucciones en <a href="/eliminacion-datos">/eliminacion-datos</a> o escribiendo a <strong>privacidad@heuristiclog.com</strong>.</p>
HTML);
});

// 2. Términos de Servicio (Obligatoria Meta App Settings > Basic + Cláusula Anti-Spam)
Route::get('/terminos-de-servicio', function () use ($renderLegalPage) {
    return $renderLegalPage('Términos de Servicio', <<<'HTML'
<h1>Términos de Servicio — Octimel (Heuristiclog)</h1>
<p><strong>Última actualización:</strong> 2026</p>
<p>Al utilizar <strong>Octimel</strong> (propiedad de <strong>Heuristiclog</strong>), la empresa cliente acepta los presentes Términos de Servicio y las políticas oficiales de la Plataforma de WhatsApp Business de Meta.</p>
<h2>1. Objeto del Servicio</h2>
<p>Octimel provee una consola SaaS para conectar cuentas de WhatsApp Business mediante Cloud API o Coexistencia, gestionar una bandeja de entrada de atención al cliente, administrar plantillas aprobadas por Meta y medir acuerdos de nivel de servicio (SLA).</p>
<h2>2. Uso Aceptable y Política Estricta Anti-Spam</h2>
<ul>
  <li>Queda estrictamente prohibido el envío de spam masivo no solicitado o mensajes a usuarios sin consentimiento previo (<em>opt-in</em>).</li>
  <li>Fuera de la ventana de atención de 24 horas, el cliente únicamente podrá enviar plantillas previamente aprobadas por Meta.</li>
  <li>Heuristiclog se reserva el derecho de suspender canales que incumplan las Políticas de Comercio o Mensajería de WhatsApp.</li>
</ul>
<h2>3. Facturación de Mensajes de Meta</h2>
<p>Cada empresa cliente mantiene su propio método de pago registrado directamente en Meta Business Manager para cubrir las tarifas por mensaje cobradas por Meta, independientemente de la suscripción de software a Octimel.</p>
<h2>4. Disponibilidad y Responsabilidad</h2>
<p>Octimel implementa colas persistentes, reintentos automáticos y controles de velocidad (incluyendo el límite de 20 mps para Coexistencia). Heuristiclog no es responsable por interrupciones temporales de la infraestructura externa de Meta.</p>
HTML);
});

// 3. Eliminación de Datos de Usuario (Data Deletion — Obligatoria Meta App Review)
Route::get('/eliminacion-datos', function () use ($renderLegalPage) {
    return $renderLegalPage('Eliminación de Datos', <<<'HTML'
<h1>Instrucciones de Eliminación de Datos — Octimel (Heuristiclog)</h1>
<p>En cumplimiento de las políticas de privacidad de Meta Platform, cualquier empresa o usuario final puede solicitar la eliminación completa de sus datos almacenados en <strong>Octimel</strong>:</p>
<ol>
  <li><strong>Revocación en Meta:</strong> Ingresa a <em>Meta Business Settings &gt; Integraciones de negocio</em> y revoca los permisos de la aplicación <strong>Octimel</strong>.</li>
  <li><strong>Solicitud directa a Heuristiclog:</strong> Envía un correo a <strong>privacidad@heuristiclog.com</strong> con el asunto <em>"Eliminación de Datos Octimel"</em> indicando tu correo registrado, número comercial o <code>WABA ID</code>.</li>
  <li><strong>Confirmación y borrado definitivo:</strong> En un plazo máximo de <strong>72 horas hábiles</strong> eliminaremos de forma permanente tokens cifrados, historiales de conversaciones en PostgreSQL y archivos multimedia almacenados en Cloudflare R2, enviándote el comprobante de confirmación.</li>
</ol>
HTML);
});
