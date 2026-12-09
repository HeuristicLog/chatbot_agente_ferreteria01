<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Panel Meta Tech Provider — App Review</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-[#FFFBF5] text-stone-900 p-4 md:p-8">
  <div class="max-w-5xl mx-auto space-y-6">
    <!-- Header -->
    <header class="bg-white rounded-3xl border border-orange-200 p-5 flex flex-wrap items-center justify-between gap-4 shadow-xs">
      <div class="flex items-center gap-3">
        <div class="w-11 h-11 rounded-2xl bg-orange-600 text-white flex items-center justify-center text-2xl">🦫</div>
        <div>
          <h1 class="font-black text-lg text-stone-900">Panel Meta Tech Provider (Laravel)</h1>
          <p class="text-xs text-stone-500">Modulos obligatorios para App Review: Mensajeria + Plantillas</p>
        </div>
      </div>
      <div class="flex items-center gap-2">
        <select id="channel-select" onchange="refreshAll()" class="bg-[#FFFBF5] border border-orange-200 rounded-xl px-3 py-2 text-xs font-bold text-stone-800"></select>
        <a href="/meta/onboarding" class="px-4 py-2 rounded-xl bg-orange-600 hover:bg-orange-700 text-white font-bold text-xs shadow">
          + Conectar WABA (v4)
        </a>
      </div>
    </header>

    <div class="grid md:grid-cols-2 gap-6">
      <!-- VIDEO 1: MENSAJERIA (whatsapp_business_messaging) -->
      <section class="bg-white rounded-3xl border border-orange-200 p-5 space-y-4 shadow-xs">
        <div class="flex items-center justify-between">
          <h2 class="font-black text-sm text-stone-900">1. Mensajeria (Video 1 — App Review)</h2>
          <button onclick="loadMessages()" class="text-xs font-bold text-orange-700 hover:underline">Actualizar</button>
        </div>

        <div class="space-y-2.5 text-xs">
          <input id="msg-to" type="text" placeholder="Telefono destino (ej: 593984407038)" class="w-full bg-[#FFFBF5] border border-orange-200 rounded-xl px-3 py-2">
          <textarea id="msg-body" rows="2" placeholder="Escribe un mensaje para enviar por WhatsApp Cloud API..." class="w-full bg-[#FFFBF5] border border-orange-200 rounded-xl px-3 py-2"></textarea>
          <button onclick="sendMessage()" class="w-full py-2.5 rounded-xl bg-orange-600 hover:bg-orange-700 text-white font-bold">
            Enviar Mensaje (POST /messages)
          </button>
          <p id="msg-feedback" class="text-[11px] font-semibold"></p>
        </div>

        <div class="border-t border-orange-100 pt-3">
          <p class="text-[11px] font-bold text-stone-500 mb-2">Mensajes enviados y respuestas recibidas via Webhook:</p>
          <div id="messages-list" class="space-y-2 max-h-72 overflow-y-auto text-xs"></div>
        </div>
      </section>

      <!-- VIDEO 2: PLANTILLAS (whatsapp_business_management) -->
      <section class="bg-white rounded-3xl border border-orange-200 p-5 space-y-4 shadow-xs">
        <div class="flex items-center justify-between">
          <h2 class="font-black text-sm text-stone-900">2. Plantillas (Video 2 — App Review)</h2>
          <button onclick="loadTemplates()" class="text-xs font-bold text-orange-700 hover:underline">Actualizar</button>
        </div>

        <div class="space-y-2.5 text-xs">
          <div class="grid grid-cols-2 gap-2">
            <input id="tpl-name" type="text" placeholder="nombre_plantilla" class="bg-[#FFFBF5] border border-orange-200 rounded-xl px-3 py-2">
            <select id="tpl-category" class="bg-[#FFFBF5] border border-orange-200 rounded-xl px-3 py-2 font-semibold">
              <option value="UTILITY">UTILITY</option>
              <option value="MARKETING">MARKETING</option>
            </select>
          </div>
          <input id="tpl-lang" type="text" value="es" placeholder="Idioma (es / en_US)" class="w-full bg-[#FFFBF5] border border-orange-200 rounded-xl px-3 py-2">
          <textarea id="tpl-body" rows="2" placeholder="Texto del cuerpo de la plantilla..." class="w-full bg-[#FFFBF5] border border-orange-200 rounded-xl px-3 py-2"></textarea>
          <button onclick="createTemplate()" class="w-full py-2.5 rounded-xl bg-stone-900 hover:bg-stone-800 text-white font-bold">
            Crear Plantilla (POST /message_templates)
          </button>
          <p id="tpl-feedback" class="text-[11px] font-semibold"></p>
        </div>

        <div class="border-t border-orange-100 pt-3">
          <p class="text-[11px] font-bold text-stone-500 mb-2">Plantillas en la WABA seleccionada:</p>
          <div id="templates-list" class="space-y-2 max-h-72 overflow-y-auto text-xs"></div>
        </div>
      </section>
    </div>
  </div>

  <script>
    async function loadChannels() {
      const sel = document.getElementById('channel-select');
      const res = await fetch('/api/meta/channels');
      const json = await res.json();
      const channels = json.data || [];
      if (channels.length === 0) {
        sel.innerHTML = '<option value="">Sin canales — Conecta una WABA primero</option>';
        return;
      }
      sel.innerHTML = channels.map(c =>
        `<option value="${c.phone_number_id}">WABA ${c.waba_id} • Phone ${c.phone_number_id} (${c.connection_type})</option>`
      ).join('');
      refreshAll();
    }

    function refreshAll() {
      loadMessages();
      loadTemplates();
    }

    async function sendMessage() {
      const pid = document.getElementById('channel-select').value;
      const to = document.getElementById('msg-to').value.trim();
      const message = document.getElementById('msg-body').value.trim();
      const fb = document.getElementById('msg-feedback');
      const res = await fetch('/api/meta/messages/send', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ phone_number_id: pid, to, message })
      });
      const json = await res.json();
      fb.textContent = json.success ? 'Enviado correctamente.' : ('Error: ' + json.message);
      fb.className = json.success ? 'text-[11px] font-semibold text-emerald-700' : 'text-[11px] font-semibold text-red-600';
      if (json.success) { document.getElementById('msg-body').value = ''; loadMessages(); }
    }

    async function loadMessages() {
      const pid = document.getElementById('channel-select').value;
      const res = await fetch(`/api/meta/messages?phone_number_id=${encodeURIComponent(pid)}`);
      const json = await res.json();
      const list = document.getElementById('messages-list');
      list.innerHTML = (json.data || []).map(m => `
        <div class="p-2.5 rounded-xl border ${m.direction === 'inbound' ? 'bg-orange-50 border-orange-200' : 'bg-[#FFFBF5] border-stone-200'}">
          <div class="flex justify-between text-[10px] font-bold text-stone-500">
            <span>${m.direction.toUpperCase()} • ${m.contact_phone || ''}</span>
            <span>${m.delivery_status || ''}</span>
          </div>
          <p class="text-stone-800 mt-0.5">${m.message_body || ''}</p>
        </div>
      `).join('') || '<p class="text-stone-400">Sin mensajes registrados aun.</p>';
    }

    async function createTemplate() {
      const pid = document.getElementById('channel-select').value;
      const fb = document.getElementById('tpl-feedback');
      const res = await fetch('/api/meta/templates', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({
          phone_number_id: pid,
          name: document.getElementById('tpl-name').value.trim(),
          category: document.getElementById('tpl-category').value,
          language: document.getElementById('tpl-lang').value.trim(),
          body_text: document.getElementById('tpl-body').value.trim()
        })
      });
      const json = await res.json();
      fb.textContent = json.success ? 'Plantilla creada en Meta.' : ('Error: ' + json.message);
      fb.className = json.success ? 'text-[11px] font-semibold text-emerald-700' : 'text-[11px] font-semibold text-red-600';
      if (json.success) loadTemplates();
    }

    async function loadTemplates() {
      const pid = document.getElementById('channel-select').value;
      if (!pid) return;
      const res = await fetch(`/api/meta/templates?phone_number_id=${encodeURIComponent(pid)}`);
      const json = await res.json();
      const list = document.getElementById('templates-list');
      list.innerHTML = (json.data || []).map(t => `
        <div class="p-2.5 rounded-xl bg-[#FFFBF5] border border-orange-100 flex items-center justify-between">
          <div>
            <p class="font-bold text-stone-900">${t.name}</p>
            <p class="text-[10px] text-stone-500">${t.category} • ${t.language}</p>
          </div>
          <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-orange-100 text-orange-800">${t.status}</span>
        </div>
      `).join('') || '<p class="text-stone-400">Sin plantillas.</p>';
    }

    document.addEventListener('DOMContentLoaded', loadChannels);
  </script>
</body>
</html>
