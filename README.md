# 🦫 Ferretería Castor — Asistente WhatsApp Cloud API + Webview Móvil Seguro

> **Stack:** FastAPI (Python 3.11) + PostgreSQL + Redis + Qdrant + WhatsApp Cloud API (Meta v22.0) + Odoo Ready  
> **Diseño:** 100% Mobile-First (Webview WhatsApp) en identidad **Naranja Castor + Crema/Blanco**  
> **Seguridad:** Cifrado Fernet (`AES + HMAC-SHA256`) en Redis + Llaves `SHA-256` + Cookies `HttpOnly/Secure` + Device Binding + Rate Limiting

---

## 📸 Vista Actual de la Interfaz

| Menú Directo en WhatsApp (`menu_castor_directo_v2`) | Webview Móvil — Tienda Naranja/Crema (Scroll Infinito) |
| :---: | :---: |
| ![Menú WhatsApp Ferretería Castor](docs/images/whatsapp_menu_castor.png) | ![Webview Móvil Ferretería Castor](docs/images/webview_tienda_castor.png) |

---

## ✨ Funcionalidades Implementadas

### 1. Menú de Bienvenida en WhatsApp (1 solo toque, sin imágenes pesadas)
* Plantilla oficial aprobada por Meta (`menu_castor_directo_v2`) con saludo corto *"Hola, soy Castor 🦫, ¿en qué te puedo ayudar?"* y **3 opciones apiladas**:
  1. **`↩ Asesor de sucursal`** → Atención humana directa en WhatsApp (sin abrir webview).
  2. **`↗ Abrir tienda`** → Abre el Webview en **Modo Tienda (`?mode=catalog`)** directo en 1 toque sin enviar mensajes intermedios.
  3. **`↗ Abrir asistente`** → Abre el Webview en **Modo Bot Exclusivo (`?mode=bot`)** directo en 1 toque.

### 2. Webview Móvil 100% Responsive (`backend/app/templates/castor_webview.html`)
* **Identidad Visual Naranja/Crema:** Paleta cálida (`#EA580C`, `#FFFBF5`, `#FFFFFF`), sin scroll horizontal, optimizada para navegador embebido de WhatsApp.
* **Scroll Infinito Real (`IntersectionObserver`):** Carga progresiva desde PostgreSQL (`GET /api/catalog/products?page=1&limit=8`) con tarjetas *skeleton* suaves.
* **Filtros y Rankings:** Buscador con debounce, selector de sucursal (Centro, Norte, Sur, Cumbayá), filtros por marca (`DeWalt`, `Makita`, `Stanley`, `Truper`, `Bosch`, `Selvalegre`, `Tornillos`), rankings **Top 5 / Top 10**, calificaciones con estrellas y reseñas.
* **Carrito Sincronizado + Checkout PostgreSQL/Odoo:** Cálculo automático de IVA (15%), retiro en sucursal o envío a domicilio, confirmación directa en WhatsApp y descuento de stock en tiempo real.
* **Asistente Castor Multimodal (Modo Bot y Burbuja Flotante):**
  * Entrada por **texto**, grabación de **notas de voz** con ondas animadas y carga de **fotos/cámara**.
  * Respuestas cortas, naturales y con **carruseles horizontales compactos** de productos reales para agregar al carrito al instante.
* **Seguimiento de Pedidos y Cartera por Rol:**
  * Detección automática de rol (**Cliente**, **Proveedor** o **Asesor Comercial**) en PostgreSQL (`business_contacts`).
  * Línea de tiempo visual de 5 pasos (`Recibido` → `Bodega` → `Despachado` → `En ruta` → `Entregado`) y resumen financiero de compras/ventas y cartera (`account_ledger_entries`).
* **Modern Web Guidance:** Modales nativos `<dialog>` con contención estricta de scroll (`dialog:not([open]) { display: none !important; }`, `overscroll-behavior: contain`).

### 3. Seguridad de Nivel Producción (`backend/app/services/webview_auth_service.py`)
1. **Cifrado en Reposo (`Fernet` AES + HMAC-SHA256):** Toda sesión en Redis se cifra con `WEBVIEW_ENCRYPTION_KEY` (jamás se guarda el teléfono en texto plano).
2. **Llaves Hasheadas (`SHA-256`):** La clave en Redis es `wv_session:<sha256(token)>`.
3. **Cero Datos en la URL + Rotación de Token de Un Solo Uso:** Al abrir el enlace, el token de URL se intercambia en servidor por una cookie `HttpOnly` nueva y la barra del navegador se limpia a `/catalogo`.
4. **Device Binding (`User-Agent`):** Si alguien copia la cookie e intenta usarla desde otro dispositivo/herramienta, recibe `401 Unauthorized`.
5. **Headers Anti-Fuga y Rate Limiting:** `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, límite de peticiones por IP en Redis y endpoint `POST /api/me/logout`.

---

## 🏛️ Arquitectura del Proyecto

```mermaid
flowchart TD
    WA["📱 WhatsApp Cloud API (Meta v22.0)"] <-->|Webhook / Plantillas| WH["webhooks.py"]
    WH --> FLOW["interactive_flow_service.py"]
    FLOW -->|Token Opaco Cifrado| WV["castor_webview.html (Naranja/Crema)"]
    WV <-->|Cookie HttpOnly + Device Binding| API["catalog_api.py"]
    API <--> AUTH["webview_auth_service.py (Fernet AES+HMAC)"]
    AUTH <--> RD[("Redis (Sesiones Cifradas + Rate Limit)")]
    API <--> PG[("PostgreSQL (Products, Orders, Contacts, Ledger)")]
```

---

## 📂 Estructura de Carpetas Clave

```text
ChatbotFlowise/
├── .env                                            # Tokens Meta, ngrok, WEBVIEW_ENCRYPTION_KEY
├── docker-compose.yml                              # Stack Docker (Backend, Postgres, Redis, Qdrant)
├── docs/images/                                    # Capturas de pantalla actualizadas
└── backend/
    ├── pyproject.toml                              # Dependencias Python (FastAPI, SQLAlchemy, cryptography)
    └── app/
        ├── api/
        │   ├── webhooks.py                         # Recepción y enrutamiento de WhatsApp
        │   └── catalog_api.py                      # API paginada, /api/me/* seguros, Chat IA y Webview
        ├── db/
        │   └── tables.py                           # Product, Order, OrderItem, BusinessContact, AccountLedgerEntry
        ├── services/
        │   ├── interactive_flow_service.py         # Menús, plantillas Meta y tarjetas CTA URL
        │   └── webview_auth_service.py             # Cifrado Fernet, rotación de tokens y Device Binding
        └── templates/
            └── castor_webview.html                 # Interfaz móvil Naranja/Crema (Tienda, Bot, Seguimiento, Cartera)
```

---

## 🔌 Endpoints Principales

| Método | Ruta | Descripción | Seguridad |
| :---: | :--- | :--- | :--- |
| `POST` | `/webhooks/whatsapp` | Recepción de mensajes y botones de Meta Cloud API | Webhook Verify Token |
| `GET` | `/catalogo` | Sirve Webview móvil (`?mode=catalog` / `?mode=bot`) | Token opaco → Cookie `HttpOnly` + `302` limpio |
| `GET` | `/api/catalog/products` | Catálogo paginado (`page`, `limit`, `brand`, `top_limit`, `q`) | Público |
| `POST` | `/api/catalog/assistant/chat` | Chat multimodal del Asistente Castor con carruseles | Sesión |
| `POST` | `/api/catalog/orders` | Crea pedido, descuenta stock y notifica en WhatsApp | Sesión / Validación |
| `GET` | `/api/me/profile` | Perfil y rol (`client` / `supplier` / `seller`) enmascarado | Cookie `HttpOnly` + Device Binding |
| `GET` | `/api/me/orders` | Seguimiento de pedidos con línea de tiempo de 5 pasos | Cookie `HttpOnly` (`401` sin sesión) |
| `GET` | `/api/me/ledger` | Compras/Ventas y Cartera (KPIs + filtros) según rol | Cookie `HttpOnly` (`401` sin sesión) |
| `POST` | `/api/me/logout` | Revoca sesión cifrada en Redis y elimina cookie | Cookie `HttpOnly` |

---

## 🚀 Despliegue Rápido Local

```powershell
# 1. Levantar todos los servicios (construye imagen con cryptography)
docker compose up -d --build

# 2. Verificar contenedores activos
docker ps

# 3. Exponer túnel HTTPS público con ngrok
ngrok http --url=usable-thorn-kabob.ngrok-free.dev 8085
```
