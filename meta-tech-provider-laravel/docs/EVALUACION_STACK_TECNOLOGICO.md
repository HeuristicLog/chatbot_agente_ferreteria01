# Evaluación de Stack Tecnológico — Octimel (Meta Tech Provider + Inbox + Analítica)

> **Propósito:** Validar objetivamente si el backend de **Octimel** debe **mantenerse en PHP 8.3 (Laravel 11)**, migrar a **Python (FastAPI)** o migrar a **TypeScript (Node.js — NestJS/Fastify)** considerando los requisitos reales de Meta Tech Provider, recursos de infraestructura, seguridad OWASP, analítica de textos/IA y velocidad del equipo.

---

## 1. Matriz Comparativa Técnica

| Criterio Clave | PHP 8.3 + Laravel 11 *(Actual)* | Python + FastAPI | TypeScript + Node.js (NestJS / Fastify) |
| :--- | :--- | :--- | :--- |
| **Cumplimiento Meta Tech Provider** | **100% ya implementado y probado** (Embedded Signup v4, Coexistencia 20 mps, Webhooks HMAC, Cost-Guard 23h50m, 26 tablas). | Requiere reescribir todo desde cero (~3–5 semanas de desarrollo + QA). | Requiere reescribir todo desde cero (~3–5 semanas de desarrollo + QA). |
| **Latencia de Webhooks (`< 5s` Meta)** | **Excelente** (~15–40 ms al encolar en PostgreSQL y devolver `200 OK`). | **Excelente** (~5–20 ms con `async/await` + Uvicorn). | **Excelente** (~5–20 ms con Event Loop no bloqueante). |
| **Colas sin Redis (VPS bajos recursos)** | **Nativo en Laravel** (`QUEUE_CONNECTION=database` sobre PostgreSQL, 0 servicios extra). | No es nativo; requiere Celery/ARQ/Dramatiq (casi siempre exige Redis/RabbitMQ) o `BackgroundTasks` (no persiste ante reinicios). | No es nativo; BullMQ exige Redis, o pg-boss sobre PostgreSQL (librería externa). |
| **Consumo de RAM en VPS pequeño (2–4 GB)** | **Bajo–Moderado** (~180–300 MB app + worker). | **Muy Bajo** (~120–220 MB, pero sube a >1 GB si carga modelos NLP locales). | **Bajo** (~150–250 MB). |
| **WebSockets en Tiempo Real (Inbox)** | **Laravel Reverb** (1er partido, PHP nativo, listo para activar cuando crezca). | Nativo en FastAPI (`WebSockets`), excelente concurrencia. | **Líder natural** (`Socket.IO` / `ws`), ideal para miles de sockets simultáneos. |
| **Seguridad OWASP & Multi-Tenant** | **Sobresaliente out-of-the-box:** Sanctum, `Crypt` (AES-256-CBC + HMAC), Rate Limiter, CSRF, Policies, Eloquent Anti-SQLi. | Buena, pero manual: hay que ensamblar JWT/Auth, cifrado, rate-limit y ORM (SQLAlchemy/Alembic) por separado. | Muy buena con NestJS (Guards, Pipes), pero requiere ensamblar cifrado, rate-limit y ORM (Prisma/Drizzle). |
| **IA, NLP y Análisis de Textos / Agentes** | **Limitado** para modelos propios; excelente consumiendo APIs (OpenAI, Gemini, microservicio Python). | **Líder absoluto** (ecosistema nativo: Pandas, Scikit-learn, LangGraph, OpenAI/Gemini SDKs, embeddings, Qdrant). | Bueno para orquestación de APIs LLM (Vercel AI SDK), inferior a Python en ciencia de datos/NLP. |
| **Unificación Frontend + Backend** | 2 lenguajes (PHP backend + TypeScript React frontend). | 2 lenguajes (Python backend + TypeScript React frontend). | **1 solo lenguaje** (TypeScript full-stack, tipos compartidos con React). |
| **Riesgo y Costo de Migración Hoy** | **Cero (\$0 / 0 semanas)** — Listo para App Review de Meta. | **Alto** — Reescribir 26 tablas, 12 controladores, cifrado, SLA, LexoRank, R2 y Cost-Guard. | **Alto** — Reescribir toda la plataforma antes de aprobar Meta App Review. |

---

## 2. Análisis por Escenario de Decisión

### Opción A: Quedarse en PHP 8.3 (Laravel 11) + Microservicio Python solo para IA/Analítica *(RECOMENDADA)*
- **Por qué gana hoy:**
  1. **Ya cumple al 100%** los requisitos técnicos de Meta Tech Provider, Coexistencia, Cost-Guard 23h 50m, Cloudflare R2, SLA al segundo, LexoRank y OWASP.
  2. **Cero dependencia de Redis** en VPS de recursos limitados gracias a colas nativas de Laravel sobre PostgreSQL.
  3. **Aprobación inmediata de Meta:** no retrasas 1 mes el *App Review* reescribiendo código que ya pasa todas las pruebas E2E.
  4. **Ya tienes Python (FastAPI) operando en el proyecto** (`backend/` del bot Ferretería Castor con Qdrant/IA): cualquier carga pesada de NLP, embeddings o clasificación LLM de textos puede vivir como microservicio Python conectado a la misma base PostgreSQL o vía HTTP interno, sin tirar a la basura el core SaaS de Laravel.

### Opción B: Migrar todo a Python (FastAPI)
- **Cuándo tendría sentido:** Solo si el equipo de Heuristiclog **no tiene desarrolladores PHP** para mantener Laravel a largo plazo y **100% del roadmap futuro** gira alrededor de agentes IA/NLP en tiempo real donde el equipo solo programa en Python.
- **Costo real:** 3 a 5 semanas de reescritura (SQLAlchemy + Alembic + Auth + cifrado AES-256 + colas persistentes con `pgqueuer`/Redis + pruebas de regresión de Meta).

### Opción C: Migrar todo a TypeScript (Node.js — NestJS / Fastify)
- **Cuándo tendría sentido:** Si la prioridad máxima fuera compartir tipos con React y soportar **decenas de miles de conexiones WebSocket simultáneas** desde el día 1 con un equipo 100% JS/TS.
- **Desventaja aquí:** Igual que FastAPI, exige reescribir todo el core ya validado y añade dependencia de Redis (`BullMQ`) o librerías extra para colas persistentes, además de ser menos fuerte que Python para analítica de datos/NLP.

---

## 3. Veredicto Final y Hoja de Ruta

| Fase | Decisión Recomendada | Justificación |
| :--- | :--- | :--- |
| **Corto Plazo (Ahora → App Review Meta)** | **Mantener Core SaaS en Laravel (PHP 8.3)** | 0 semanas de retraso, 100% funcional, colas en PostgreSQL sin Redis, seguridad OWASP completa. |
| **Analítica de Textos / IA / Bot** | **Arquitectura Híbrida: Laravel (Core SaaS + Meta) + FastAPI/Python (IA, NLP y Scripts Chatwoot)** | Lo mejor de ambos mundos: Laravel garantiza estabilidad transaccional/seguridad Meta y Python ejecuta NLP/LLM/reportes Excel avanzados. |
| **Revisión a 6 meses (Post-Tracción)** | Evaluar unificación solo si el equipo crece exclusivamente en Python o TypeScript | Migrar **después** de tener el sello de Meta Tech Provider aprobado y clientes facturando, nunca antes. |
