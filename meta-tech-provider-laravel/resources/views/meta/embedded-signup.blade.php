<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Conectar WhatsApp Business — Embedded Signup v4</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-[#FFFBF5] text-stone-900 flex items-center justify-center p-4">
  <div class="max-w-md w-full bg-white rounded-3xl shadow-xl border border-orange-200 p-6 space-y-5">
    <div class="flex items-center gap-3">
      <div class="w-11 h-11 rounded-2xl bg-orange-600 text-white flex items-center justify-center text-2xl shadow">🦫</div>
      <div>
        <h1 class="font-black text-base text-stone-900">Conectar WhatsApp Business</h1>
        <p class="text-xs text-stone-500">Meta Embedded Signup v4 • Tech Provider</p>
      </div>
    </div>

    <div class="bg-[#FFFBF5] rounded-2xl p-4 border border-orange-100 text-xs text-stone-600 space-y-1.5">
      <p><strong>Al conectar tu cuenta:</strong></p>
      <p>• Autorizas mensajeria y plantillas en tu WABA.</p>
      <p>• Suscribimos el webhook y registramos tu numero automaticamente.</p>
      <p>• Tu token se guarda cifrado AES-256 en el servidor.</p>
    </div>

    <button id="btn-launch-signup" onclick="launchWhatsAppSignup()" class="w-full py-3 px-4 rounded-xl bg-orange-600 hover:bg-orange-700 text-white font-bold text-sm shadow-lg active:scale-[0.98] transition">
      Conectar con Facebook Login for Business
    </button>

    <div id="status-box" class="hidden rounded-xl p-3 text-xs border"></div>

    <div class="text-center pt-1">
      <a href="/meta/panel" class="text-xs font-bold text-orange-700 hover:underline">Ir al Panel de App Review →</a>
    </div>
  </div>

  <!-- Facebook JavaScript SDK -->
  <script async defer crossorigin="anonymous" src="https://connect.facebook.net/en_US/sdk.js"></script>
  <script>
    const META_APP_ID = @json(config('meta.app_id'));
    const META_CONFIG_ID = @json(config('meta.config_id'));
    const META_GRAPH_VERSION = @json(config('meta.graph_version', 'v22.0'));

    let capturedSession = { waba_id: null, phone_number_id: null };
    let capturedCode = null;

    window.fbAsyncInit = function () {
      FB.init({
        appId: META_APP_ID,
        autoLogAppEvents: true,
        xfbml: true,
        version: META_GRAPH_VERSION
      });
    };

    // Session Logging: validar origenes oficiales de Facebook y capturar WA_EMBEDDED_SIGNUP
    window.addEventListener('message', (event) => {
      if (!['https://www.facebook.com', 'https://web.facebook.com'].includes(event.origin)) {
        return;
      }
      try {
        const data = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
        if (data && data.type === 'WA_EMBEDDED_SIGNUP') {
          if (data.event === 'FINISH') {
            capturedSession.waba_id = data.data?.waba_id || null;
            capturedSession.phone_number_id = data.data?.phone_number_id || null;
            showStatus('info', `WABA detectada: ${capturedSession.waba_id} | Phone ID: ${capturedSession.phone_number_id}`);
            tryCompleteOnboarding();
          } else if (data.event === 'CANCEL') {
            showStatus('warn', 'Flujo cancelado por el usuario.');
          } else if (data.event === 'ERROR') {
            showStatus('error', 'Error en Embedded Signup: ' + (data.data?.error_message || 'desconocido'));
          }
        }
      } catch (e) {}
    });

    // Lanzar Embedded Signup v4 (sin featureType de coexistencia en Fase 1)
    function launchWhatsAppSignup() {
      if (typeof FB === 'undefined') {
        showStatus('error', 'El SDK de Facebook aun esta cargando. Intenta en 2 segundos.');
        return;
      }
      FB.login(
        function (response) {
          if (response.authResponse && response.authResponse.code) {
            capturedCode = response.authResponse.code;
            showStatus('info', 'Codigo OAuth recibido. Activando canal en el backend Laravel...');
            tryCompleteOnboarding();
          } else {
            showStatus('warn', 'No se recibio autorizacion de Facebook.');
          }
        },
        {
          config_id: META_CONFIG_ID,
          response_type: 'code',
          override_default_response_type: true,
          extras: {
            sessionInfoVersion: '3'
          }
        }
      );
    }

    async function tryCompleteOnboarding() {
      if (!capturedCode || !capturedSession.waba_id || !capturedSession.phone_number_id) {
        return;
      }
      try {
        const res = await fetch('/api/meta/onboarding/complete', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
          body: JSON.stringify({
            code: capturedCode,
            waba_id: capturedSession.waba_id,
            phone_number_id: capturedSession.phone_number_id,
            connection_type: 'cloud_api'
          })
        });
        const json = await res.json();
        if (json.success) {
          showStatus('success', 'Canal conectado, WABA suscrita y numero registrado con exito.');
        } else {
          showStatus('error', json.message || 'Error activando canal.');
        }
      } catch (err) {
        showStatus('error', 'Error de red enviando datos al backend Laravel.');
      }
    }

    function showStatus(type, msg) {
      const box = document.getElementById('status-box');
      const styles = {
        info: 'bg-orange-50 text-orange-900 border-orange-200',
        success: 'bg-emerald-50 text-emerald-800 border-emerald-200',
        warn: 'bg-amber-50 text-amber-900 border-amber-200',
        error: 'bg-red-50 text-red-800 border-red-200'
      };
      box.className = `rounded-xl p-3 text-xs border font-semibold ${styles[type] || styles.info}`;
      box.textContent = msg;
      box.classList.remove('hidden');
    }
  </script>
</body>
</html>
