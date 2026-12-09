# 🔒 Manual Integral de Seguridad, Endpoints, URLs y Funcionamiento — Ferretería Castor

> **Proyecto:** Chatbot WhatsApp Cloud API (Meta v22.0) + Webview Móvil Seguro Ferretería Castor  
> **Versión:** 2.1 (Documentación Completa de Endpoints, Rutas, URLs y Defensa en Profundidad)  
> **Stack:** FastAPI (Python 3.11) • PostgreSQL • Redis • Qdrant • Cryptography (`Fernet 51.0`) • HTTPS/TLS  
> **Archivos auditados:** `backend/app/services/webview_auth_service.py`, `backend/app/api/catalog_api.py`, `backend/app/api/webhooks.py`, `backend/app/services/interactive_flow_service.py`, `backend/app/templates/castor_webview.html`

---

## 1. Funcionamiento Integral del Sistema

### 1.1 Flujo en WhatsApp (Menú de 5 Opciones Adaptado al Rol)
Cuando un usuario escribe a **Ferretería Castor** en WhatsApp:
1. `POST /webhooks/whatsapp` recibe el evento oficial de Meta Cloud API y lo deduplica atómicamente en Redis (`evo_msg_seen:<msg_id>`).
2. `send_welcome_menu()` consulta el número en la tabla `business_contacts` de PostgreSQL:
   * **Si NO está registrado como proveedor** (o tiene `role = 'client'`) $\rightarrow$ el sistema lo clasifica automáticamente como **Cliente**.
   * **Si SÍ está registrado con `role = 'supplier'`** $\rightarrow$ el sistema lo clasifica automáticamente como **Proveedor**.
3. WhatsApp despliega **1 sola lista interactiva limpia (`Ver opciones ☰`)** con 5 opciones:
   * **1. 👨‍💼 Asesor de sucursal:** Se atiende 100% en WhatsApp con agente humano (no abre Webview).
   * **2. 🛍️ Abrir tienda (`?mode=catalog`):** Webview móvil Naranja/Crema dedicado **exclusivamente** a productos con scroll infinito (`page` + `limit`), filtros por marca, Top 5/10, carrito y checkout.
   * **3. 🦫 Abrir asistente (`?mode=bot`):** Webview a pantalla completa con chat IA multimodal (texto, notas de voz y fotos) + carruseles compactos de productos.
   * **4. 📦 Seguimiento de pedido / 🚚 Seguimiento de entregas (`?mode=tracking`):** Vista independiente minimalista con línea de tiempo visual de 5 pasos (`Recibido` $\rightarrow$ `Bodega` $\rightarrow$ `Despachado` $\rightarrow$ `En ruta` $\rightarrow$ `Entregado`).
   * **5. 💳 Mis compras y cartera / 💼 Mis ventas y cartera (`?mode=ledger`):** Vista independiente adaptada al rol con 3 tarjetas KPI (Total, Pagado/Cobrado, Pendiente) y filtros de entrega y saldo.

---

## 2. Arquitectura de Protección de URLs y Datos (Cero Exposición)

```mermaid
sequenceDiagram
    participant U as 📱 Usuario (WhatsApp)
    participant Bot as 🤖 Backend WhatsApp
    participant Redis as 🗄️ Redis (Cifrado Fernet)
    participant Web as 🌐 Webview Móvil
    participant API as ⚙️ Endpoints /api/me/*

    U->>Bot: Selecciona "Mis compras y cartera"
    Bot->>Redis: Genera token opaco aleatorio (wv_9xK2...)<br/>Key: SHA-256(token) → Val: Fernet(AES+HMAC){phone, role, name}
    Bot-->>U: Envía enlace con token 1-uso: /catalogo?mode=ledger&t=wv_9xK2...
    U->>Web: Abre el Webview dentro de WhatsApp
    Web->>API: GET /catalogo?mode=ledger&t=wv_9xK2...
    API->>Redis: 1) Valida y DESTRUYE token de URL (One-Time)<br/>2) Emite NUEVA cookie atada al User-Agent (Device Binding)
    API-->>Web: 302 Redirect a /catalogo?mode=ledger + Set-Cookie: HttpOnly; Secure; SameSite=Lax
    Web->>Web: history.replaceState() limpia la barra del navegador
    Web->>API: GET /api/me/ledger (envía cookie automática, SIN teléfono en URL)
    API->>Redis: Descifra sesión Fernet + verifica huella User-Agent + Rate Limit
    API-->>Web: Devuelve SOLO los datos del rol autenticado (Cliente o Proveedor)
```

---

## 3. Las 6 Capas de Seguridad Activas

| Capa | Mecanismo Implementado | Archivo / Función | Qué Protege |
| :--- | :--- | :--- | :--- |
| **1. Token Opaco (192 bits)** | `secrets.token_urlsafe(24)` | `webview_auth_service.py` → `create_webview_token()` | La URL nunca contiene teléfono, nombre ni rol. No es decodificable. |
| **2. Cifrado Fernet (`AES + HMAC-SHA256`) + Key `SHA-256`** | `cryptography.fernet.Fernet` + `hashlib.sha256` | `webview_auth_service.py` → `encrypt_payload()`, `_hash_token()` | En Redis la llave es `wv_session:<sha256(token)>` y el valor es ciphertext `gAAAAAB...` cifrado con `WEBVIEW_ENCRYPTION_KEY` (`.env`). |
| **3. Rotación One-Time + Redirect `302`** | `exchange_url_token_for_session()` | `catalog_api.py` → `serve_catalog_webview()` | Al abrir `?t=...`, el token inicial se destruye en Redis y se rota a una cookie nueva. Si un enlace heredado trae `?phone=`, se cifra y redirige con `302` limpio. |
| **4. Cookie Blindada + Limpieza de Barra** | `HttpOnly`, `Secure` (HTTPS), `SameSite=Lax`, TTL 2h | `catalog_api.py` + `castor_webview.html` | Invisible a JavaScript (anti-XSS), solo viaja por HTTPS y `history.replaceState()` borra tokens del historial del navegador. |
| **5. Device Binding (`User-Agent`)** | `SHA-256(User-Agent)` + `hmac.compare_digest()` | `webview_auth_service.py` → `resolve_webview_session()` | Si alguien roba la cookie e intenta usarla desde otro dispositivo o `curl`, el servidor bloquea con **`401 Unauthorized`**. |
| **6. Perímetro HTTP + Rate Limit + Logout** | `80 req/min` en Redis, `no-store`, `no-referrer`, `nosniff` | `catalog_api.py` → `_apply_security_headers()`, `logout_webview_session()` | Frena fuerza bruta (`429`), evita caché local de saldos, bloquea fuga `Referer` y permite revocación inmediata (`POST /api/me/logout`). |

---

## 4. Catálogo Exhaustivo de Endpoints, Rutas y Protección de Datos

### 4.1 Rutas de Webview y Sesión Segura (Privadas / Autenticadas)

| Método | Ruta / URL | Función y Flujo | Datos que Recibe / Devuelve | Mecanismo de Seguridad | Rechazo ante Abuso |
| :---: | :--- | :--- | :--- | :--- | :--- |
| `GET` | `/catalogo` | Punto de entrada del Webview móvil (`?mode=catalog\|bot\|tracking\|ledger`). | Recibe `?t=wv_...` (token 1-uso) o cookie existente. Devuelve HTML móvil Naranja/Crema. | Rotación One-Time en Redis (`302` a URL limpia), cookie `HttpOnly` + `Secure` + `SameSite=Lax`, Device Binding y headers `no-store`, `nosniff`, `no-referrer`. | Token reutilizado o manipulado no emite sesión; la vista privada exige cookie válida. |
| `GET` | `/api/me/profile` | Devuelve identidad y rol (`client` / `supplier` / `seller`) del usuario autenticado. | **No recibe teléfono en URL.** Devuelve `name`, `role`, `role_label`, `masked_phone` (`••••7038`), `sucursal`. | Cookie `HttpOnly` $\rightarrow$ `SHA-256` key $\rightarrow$ descifrado Fernet + Device Binding (`User-Agent`) + Rate Limit. | Sin sesión válida devuelve perfil `authenticated: false` (invitado) sin datos sensibles. |
| `GET` | `/api/me/orders` | Seguimiento visual de pedidos/entregas con línea de tiempo de 5 pasos. | **Sin parámetros de identidad.** Devuelve pedidos propios con `step_index`, `progress_pct`, `what_is_left` e `items`. | Autenticación estricta por cookie cifrada Fernet + Device Binding + filtrado SQL por el teléfono de sesión. | **`401 Unauthorized`** si no hay cookie válida o cambia el dispositivo; **`429`** si hay ráfaga. |
| `GET` | `/api/me/ledger` | Compras/Ventas y estado de cartera (KPIs + filtros `all`, `delivered`, `in_progress`, `pending_payment`). | Recibe solo `status_filter`. Devuelve KPIs y movimientos **exclusivos del rol y teléfono en sesión**. | Cookie `HttpOnly` cifrada Fernet + Device Binding + Rate Limit + etiquetas/consultas aisladas por rol en servidor. | **`401 Unauthorized`** sin sesión o replay; **`429`** por abuso. |
| `POST` | `/api/me/logout` | Cierra sesión inmediatamente revocando el acceso del dispositivo. | Sin cuerpo requerido. Elimina clave en Redis y borra cookie del navegador. | `revoke_webview_session()` borra `wv_session:<sha256(token)>` en Redis + `delete_cookie()`. | Cualquier petición posterior con esa cookie recibe **`401 Unauthorized`** al instante. |

### 4.2 Rutas de Catálogo, Asistente IA y Pedidos

| Método | Ruta / URL | Función y Flujo | Datos que Recibe / Devuelve | Mecanismo de Seguridad | Rechazo ante Abuso |
| :---: | :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/catalog/categories` | Lista categorías activas con conteo de productos. | Sin datos personales. Devuelve lista pública de categorías. | Solo lectura de productos `is_active = True` mediante consultas parametrizadas SQLAlchemy (anti-SQL Injection). | `500` controlado sin exponer trazas internas. |
| `GET` | `/api/catalog/products` | Catálogo paginado para scroll infinito (`page`, `limit`, `category`, `brand`, `top_limit`, `q`, `sucursal`). | Devuelve lote de productos (`data`, `count`, `total`, `has_more`) con marcas, estrellas y stock. | Consultas ORM parametrizadas (anti-SQLi) + validación de límites (`limit <= 100`, `page >= 1`). | **`422 Unprocessable Entity`** si `page < 1` o `limit > 100`. |
| `GET` | `/api/catalog/products/{product_id}` | Detalle de un producto puntual por UUID. | Recibe UUID del producto. Devuelve ficha técnica y stock. | Validación estricta de formato `uuid.UUID` antes de consultar PostgreSQL. | **`404 Not Found`** / error controlado si el UUID es inválido. |
| `POST` | `/api/catalog/assistant/chat` | Motor conversacional multimodal del Asistente Castor (texto, audio, foto). | Recibe `message`, `message_type`, `image_url` (opcional). Devuelve respuesta corta, carrusel y chips. | Validación Pydantic (`AssistantChatRequest`), consultas ORM seguras, sanitización HTML en frontend (`escapeHtml()` anti-XSS). | **`422`** en payload malformado; sin ejecución de HTML/JS en respuestas. |
| `POST` | `/api/catalog/orders` | Procesa carrito, descuenta stock en PostgreSQL, registra orden y notifica por WhatsApp. | Recibe `items`, `delivery_type`, `payment_method`, `customer_name`, `customer_phone` (o `session_auth`). | Si `customer_phone == "session_auth"`, el servidor resuelve el teléfono desde la cookie cifrada Fernet. Valida stock real y calcula precios/IVA (15%) **en el servidor** (jamás confía en totales del frontend). | **`400 Bad Request`** por stock insuficiente o producto inactivo; **`422`** por cantidad `< 1`. |
| `GET` | `/api/catalog/orders/{order_number}` | Consulta puntual de estado de orden por código (`CAST-2026-XXXX`). | Recibe código de orden. Devuelve estado, items y totales. | Normalización de cadena + consulta parametrizada; no expone datos internos de otros clientes. | **`404 Not Found`** si la orden no existe. |

### 4.3 Rutas de Integración WhatsApp, Webhooks y Salud

| Método | Ruta / URL | Función y Flujo | Datos que Recibe / Devuelve | Mecanismo de Seguridad | Rechazo ante Abuso |
| :---: | :--- | :--- | :--- | :--- | :--- |
| `GET` | `/webhooks/whatsapp` | Verificación inicial del Webhook con Meta Cloud API. | `hub.mode`, `hub.verify_token`, `hub.challenge`. | Compara estrictamente `hub.verify_token == settings.WHATSAPP_VERIFY_TOKEN` (`.env`). | **`403 Forbidden`** si el token de verificación no coincide. |
| `POST` | `/webhooks/whatsapp` | Recibe mensajes, botones y listas de WhatsApp y enruta los 5 flujos. | Payload JSON de Meta Cloud API. | Deduplicación atómica en Redis (`nx=True`, TTL 300s), sanitización de texto y detección de rol desde PostgreSQL. | Ignora duplicados (`duplicate_webhook`); listo para firma `X-Hub-Signature-256`. |
| `POST` | `/webhooks/chatwoot` | Sincronización de eventos desde agentes humanos en Chatwoot. | Payload de eventos de conversación. | Protección anti-eco en Redis (`cw_to_evo` / `bot_sent`) para evitar bucles infinitos. | Ignora ecos propios. |
| `GET` | `/health` y `/ready` | Verificación de estado del contenedor Docker y balanceadores. | Respuesta ligera `{status: "ok"}`. | Sin datos sensibles ni consultas pesadas. | N/A |

---

## 5. Matriz de Escenarios de Ataque y Defensa Verificada

| Escenario de Ataque | Intento del Atacante | Defensa Activa en Ferretería Castor | Evidencia de Prueba |
| :--- | :--- | :--- | :--- |
| **Suplantación URL (IDOR)** | Cambia `?phone=593...` o llama a `/api/me/ledger?phone=593...` | Endpoints `/api/me/*` ignoran parámetros de URL y exigen cookie cifrada. | ✅ `401 Unauthorized` |
| **Reenvío de Link de WhatsApp** | Abre el mismo enlace `?t=wv_...` ya usado por el titular | *One-Time Rotation* destruye el token inicial al primer clic. | ✅ Token invalidado |
| **Robo de Cookie (Otro Equipo)** | Copia `castor_wv_session` y lo ejecuta desde `curl` u otro navegador | *Device Binding* detecta cambio de `User-Agent` (`hmac.compare_digest`). | ✅ `401 Unauthorized` |
| **Lectura de Redis (Dump)** | Ejecuta `KEYS *` y `GET` dentro del servidor Redis | Llaves `SHA-256` y valores Fernet `gAAAAAB...` sin teléfono plano. | ✅ `gAAAAABrEL5N...` ilegible |
| **Robo de Sesión vía XSS** | Intenta ejecutar `document.cookie` desde JavaScript | Cookie marcada como `HttpOnly` + escape HTML (`escapeHtml`). | ✅ Invisible a JS |
| **Fuerza Bruta / Scraping** | Envía ráfagas rápidas contra `/api/me/*` | Rate limiter deslizante en Redis (80 req/min por IP). | ✅ `429 Too Many Requests` |
| **Manipulación de Precios** | Modifica el total en el navegador antes de comprar | `POST /api/catalog/orders` recalcula precios e IVA 15% desde PostgreSQL. | ✅ Precio real de BD |

---

## 6. Cumplimiento Normativo y Guía Operativa

### 6.1 Alineación con Estándares
* **OWASP API Security Top 10 (2023):** Mitigación directa de **API1 (BOLA/IDOR)**, **API2 (Broken Authentication)**, **API3 (BOPLA — precios calculados en servidor)** y **API4 (Unrestricted Resource Consumption — Rate Limit + paginación)**.
* **LOPDP Ecuador (Arts. 37–39):** Minimización de datos en URLs, cifrado en tránsito (TLS/HTTPS), cifrado autenticado en reposo (Fernet) y enmascaramiento visual (`••••••••7038`).

### 6.2 Rotación de Llave Maestra (`WEBVIEW_ENCRYPTION_KEY`)
```powershell
# 1. Generar nueva llave Fernet
docker exec ferreteria-backend python -c "from cryptography.fernet import Fernet; print(Fernet.generate_key().decode())"

# 2. Actualizar WEBVIEW_ENCRYPTION_KEY en .env (nunca subir .env a Git)
# 3. Recrear el contenedor backend
docker compose up -d --force-recreate backend
```
