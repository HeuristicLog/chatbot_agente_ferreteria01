# 🔒 Guía de Seguridad de Datos y Protección de URLs — Ferretería Castor

> **Proyecto:** Chatbot WhatsApp Cloud API + Webview Móvil Ferretería Castor  
> **Versión:** 2.0 (Seguridad Cifrada en Producción)  
> **Componentes auditados:** `backend/app/services/webview_auth_service.py`, `backend/app/api/catalog_api.py`, `backend/app/services/interactive_flow_service.py`, `backend/app/templates/castor_webview.html`

---

## 1. ¿Cuál era el riesgo original en las URLs?

En integraciones tradicionales de WhatsApp con páginas web (Webviews), es común pasar el número del cliente directamente en la dirección web, por ejemplo:

```text
❌ INSEGURO:
https://tu-dominio.com/catalogo?mode=ledger&phone=593984407038
```

**¿Por qué esto representa un riesgo grave?**
1. **Suplantación de identidad (IDOR):** Cualquier persona que cambie el número en la barra del navegador (`593984407038` $\rightarrow$ `593987621657`) podría ver pedidos, compras, ventas o saldos de cartera de otro cliente o proveedor.
2. **Exposición en historiales y capturas:** Las URLs quedan guardadas en el historial del navegador, en logs de servidores proxy, en capturas de pantalla compartidas y en cabeceras `Referer`.
3. **Reenvío de enlaces:** Si un cliente reenvía el enlace de WhatsApp a otra persona, le estaría entregando acceso abierto a su cuenta.

---

## 2. Cómo funciona la arquitectura segura implementada

En **Ferretería Castor** eliminamos la exposición de datos personales en la URL mediante un flujo de **Token Opaco de Un Solo Uso + Cifrado Fernet (`AES + HMAC-SHA256`) en Redis + Cookie `HttpOnly` + Device Binding**.

```mermaid
sequenceDiagram
    participant U as 📱 Usuario (WhatsApp)
    participant Bot as 🤖 Backend WhatsApp
    participant Redis as 🗄️ Redis (Cifrado Fernet)
    participant Web as 🌐 Webview Móvil
    participant API as ⚙️ Endpoints /api/me/*

    U->>Bot: Toca "Mis compras y cartera"
    Bot->>Redis: Genera token opaco aleatorio (wv_9xK2...)<br/>Guarda key SHA-256(token) → Fernet(AES+HMAC){phone, role, name}
    Bot-->>U: Envía enlace con token de 1 solo uso: /catalogo?mode=ledger&t=wv_9xK2...
    U->>Web: Abre el enlace en el Webview
    Web->>API: GET /catalogo?mode=ledger&t=wv_9xK2...
    API->>Redis: 1) Valida y DESTRUYE token inicial (One-Time)<br/>2) Crea NUEVA cookie atada al User-Agent del celular
    API-->>Web: 302 Redirect a /catalogo?mode=ledger + Set-Cookie: HttpOnly; Secure; SameSite=Lax
    Web->>Web: history.replaceState() limpia la barra del navegador
    Web->>API: GET /api/me/ledger (envía cookie automática, SIN teléfono en URL)
    API->>Redis: Descifra sesión con Fernet + verifica huella User-Agent
    API-->>Web: Devuelve SOLO los datos del rol autenticado (Cliente o Proveedor)
```

---

## 3. Las 6 Capas de Seguridad Activas

### Capa 1: Token Opaco Criptográfico (Cero datos dentro de la URL)
* **Dónde está:** `create_webview_token()` en `backend/app/services/webview_auth_service.py`.
* **Cómo funciona:** Se genera un identificador aleatorio de 192 bits con `secrets.token_urlsafe(24)` (ej. `wv_Jtseo9fNX...`).
* **Por qué es seguro:** El token **no contiene** el teléfono, el nombre ni el rol en su interior. Aunque alguien lo copie o intente decodificarlo en Base64, no existe ninguna información personal dentro del texto.

### Capa 2: Cifrado Autenticado en Reposo (`Fernet`: AES + HMAC-SHA256) y Llaves Hasheadas
* **Dónde está:** `encrypt_payload()`, `decrypt_payload()` y `_hash_token()` en `backend/app/services/webview_auth_service.py`.
* **Cómo funciona:**
  * La llave en Redis **no es el token en claro**, sino su hash criptográfico `wv_session:<SHA-256(token)>`.
  * El valor guardado en Redis está **encriptado con Fernet** (`gAAAAAB...`) usando la llave maestra `WEBVIEW_ENCRYPTION_KEY` almacenada en `.env`.
  * Fernet combina cifrado simétrico **AES** (confidencialidad) con firma **HMAC-SHA256** (integridad: si se altera un solo bit del texto cifrado, el servidor lo rechaza automáticamente).
* **Por qué es seguro:** Incluso si un atacante lograra inspeccionar la memoria de Redis, solo vería hashes SHA-256 y bloques cifrados ilegibles; jamás vería números telefónicos ni roles en texto plano.

### Capa 3: Rotación de Token de Un Solo Uso (*One-Time URL Token Rotation*)
* **Dónde está:** `exchange_url_token_for_session()` en `backend/app/services/webview_auth_service.py` y `serve_catalog_webview()` en `backend/app/api/catalog_api.py`.
* **Cómo funciona:**
  1. Cuando el usuario abre el enlace `?t=wv_...` enviado por WhatsApp, el servidor **borra inmediatamente ese token inicial** en Redis.
  2. En el mismo instante, emite un **segundo token nuevo** exclusivamente para la cookie de sesión y realiza un `302 Redirect` a la URL limpia (`/catalogo?mode=ledger`).
  3. Incluso si alguien accede mediante un enlace heredado con `?phone=...`, el servidor lo intercepta en el backend, lo convierte en sesión cifrada y redirige inmediatamente con `302` para que el número desaparezca de la barra de direcciones.
* **Por qué es seguro:** Si el usuario reenvía el mensaje de WhatsApp o alguien ve el link inicial, **el token de la URL ya expiró tras el primer uso** y no concede acceso.

### Capa 4: Cookie Blindada (`HttpOnly`, `Secure`, `SameSite=Lax`) + Limpieza del Navegador
* **Dónde está:** `serve_catalog_webview()` en `backend/app/api/catalog_api.py` y `castor_webview.html`.
* **Atributos de la cookie `castor_wv_session`:**
  * **`HttpOnly`:** Impide que cualquier código JavaScript (protección contra ataques XSS) pueda leer o robar la cookie con `document.cookie`.
  * **`Secure`:** En HTTPS (ngrok / producción), el navegador solo envía la cookie por conexiones cifradas TLS.
  * **`SameSite=Lax`:** Protege contra ataques de falsificación de solicitudes entre sitios (CSRF).
  * **Expiración automática (`TTL = 2 horas`):** La sesión caduca sola si el usuario deja de usarla.
* **Limpieza de barra:** El frontend ejecuta `window.history.replaceState(...)` al cargar para no dejar tokens en el historial del navegador.

### Capa 5: *Device Binding* (Vinculación al Dispositivo/Navegador)
* **Dónde está:** `_hash_user_agent()` y `resolve_webview_session()` en `backend/app/services/webview_auth_service.py`.
* **Cómo funciona:**
  * Al crear la sesión, se guarda dentro del payload cifrado una huella `SHA-256` del `User-Agent` del navegador móvil del usuario.
  * En cada consulta a `/api/me/profile`, `/api/me/orders` y `/api/me/ledger`, el servidor compara la huella entrante con la almacenada usando `hmac.compare_digest()` (comparación en tiempo constante contra *timing attacks*).
* **Por qué es seguro:** Si un atacante roba la cookie `castor_wv_session` e intenta usarla desde otro celular, computadora o herramienta como `curl`/`Postman`, el servidor detecta el cambio de dispositivo y responde **`401 Unauthorized`**.

### Capa 6: Rate Limiting, Cabeceras HTTP Anti-Fuga y Revocación de Sesión
* **Rate Limiting en Redis (`check_rate_limit`):** Limita el número de peticiones por IP (máx. 80 por minuto) en los endpoints privados; si se excede, bloquea con **`429 Too Many Requests`** (protección contra fuerza bruta y scraping).
* **Cabeceras de seguridad HTTP (`_apply_security_headers`):**
  * `Cache-Control: no-store, no-cache, must-revalidate, private` $\rightarrow$ evita que teléfonos compartidos o proxies guarden en caché pantallas con saldos o pedidos.
  * `X-Content-Type-Options: nosniff` $\rightarrow$ previene ejecución de archivos maliciosos disfrazados.
  * `Referrer-Policy: no-referrer` $\rightarrow$ impide que el navegador filtre la URL actual a sitios externos.
  * `Permissions-Policy: geolocation=(), payment=()` $\rightarrow$ restringe APIs sensibles innecesarias.
* **Cierre de sesión inmediato (`POST /api/me/logout`):** Elimina el registro cifrado en Redis y borra la cookie del navegador al instante.
* **Enmascaramiento visual (`mask_phone`):** En pantalla nunca se muestra el teléfono completo, únicamente los últimos 4 dígitos (`••••••••7038`).

---

## 4. Matriz de Escenarios de Ataque y Defensa

| Escenario de Ataque | Qué intenta hacer el atacante | Cómo responde Ferretería Castor |
| :--- | :--- | :--- |
| **Cambiar el número en la URL** | Escribe `?phone=593...` o llama a `/api/me/ledger?phone=593...` | Los endpoints `/api/me/*` **ignoran parámetros de URL** y exigen cookie cifrada válida → **`401 Unauthorized`**. |
| **Reutilizar un link reenviado** | Abre el mismo enlace `?t=wv_...` que otro usuario ya abrió | El token inicial fue destruido en el primer uso (*One-Time Rotation*) → **sin acceso**. |
| **Robar la cookie y usarla en otra PC** | Copia `castor_wv_session` y hace petición con `curl` u otro navegador | Falla el **Device Binding (`User-Agent`)** → **`401 Unauthorized`**. |
| **Inspeccionar la memoria de Redis** | Ejecuta `KEYS *` y `GET` dentro del servidor Redis | Solo ve llaves `SHA-256` y texto cifrado Fernet `gAAAAAB...`; sin la llave `.env` es ilegible. |
| **Inyección XSS para leer sesión** | Intenta ejecutar `document.cookie` | La cookie es **`HttpOnly`**, invisible para JavaScript. |
| **Fuerza bruta sobre endpoints** | Envía cientos de peticiones por segundo | El **Rate Limiter en Redis** bloquea la IP con **`429 Too Many Requests`**. |
| **Ver datos en caché del celular** | Presiona "Atrás" tras cerrar sesión | `Cache-Control: no-store` impide almacenar páginas privadas en caché. |

---

## 5. Guía Operativa para Administradores

### 5.1 Gestión de la Llave de Cifrado (`WEBVIEW_ENCRYPTION_KEY`)
* La llave maestra vive únicamente en el archivo `.env` (excluido de Git mediante `.gitignore`).
* **Nunca** subas el archivo `.env` a GitHub ni compartas `WEBVIEW_ENCRYPTION_KEY` por canales públicos.
* Para rotar la llave en producción (ej. cada 6 meses):
  1. Genera una nueva llave Fernet:
     ```powershell
     docker exec ferreteria-backend python -c "from cryptography.fernet import Fernet; print(Fernet.generate_key().decode())"
     ```
  2. Reemplaza `WEBVIEW_ENCRYPTION_KEY` en `.env`.
  3. Recrea el contenedor backend:
     ```powershell
     docker compose up -d --force-recreate backend
     ```
  *(Nota: al rotar la llave, todas las sesiones activas caducan inmediatamente y los usuarios obtienen una nueva al volver a tocar cualquier opción en WhatsApp).*

### 5.2 Regla de Roles (Cliente vs Proveedor)
* La tabla `business_contacts` en PostgreSQL controla el rol de cada número:
  * **No registrado** o `role = 'client'` $\rightarrow$ acceso exclusivo a **Mis Compras y Cartera** y **Seguimiento de Pedidos** de su propio número.
  * `role = 'supplier'` $\rightarrow$ acceso exclusivo a **Mis Ventas y Cobros** y **Seguimiento de Entregas** de su propio número.
  * El rol siempre se resuelve **en el servidor**; el usuario jamás puede cambiar su propio rol desde el navegador.

### 5.3 Recomendaciones Adicionales para Salida a Producción
1. **Certificado SSL/TLS válido (HTTPS):** Obligatorio en el dominio definitivo para que el atributo `Secure` de las cookies esté siempre activo.
2. **Validación `X-Hub-Signature-256` en `/webhooks/whatsapp`:** Verificar la firma criptográfica HMAC de Meta en cada webhook entrante usando el *App Secret* de Meta.
3. **Token Permanente de Usuario del Sistema en Meta:** Reemplazar el token temporal de pruebas de 24h por un System User Token permanente.
4. **Confirmación OTP por WhatsApp (opcional):** Para operaciones financieras críticas (ej. aprobar compras a crédito superiores a \$500), enviar un código de 6 dígitos al WhatsApp antes de confirmar.
