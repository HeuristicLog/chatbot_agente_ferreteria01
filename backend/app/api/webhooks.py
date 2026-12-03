"""
WhatsApp Webhook Router — Interactive Flow Engine
Handles both text messages and interactive button/list replies.
Routes to guided flows or LangChain AI for free-text questions.
"""
import logging
import httpx
import json
import os
from datetime import datetime
from typing import Dict, Any, Optional
from fastapi import APIRouter, Depends, HTTPException, status, Body, Request, Response
from fastapi.responses import PlainTextResponse
from sqlalchemy.ext.asyncio import AsyncSession
import redis.asyncio as redis

from app.db.session import get_db_session
from app.dependencies import get_redis, verify_internal_auth
from app.domain.models import IncomingWhatsAppMessage
from app.db.tables import Message as DBMessage
from app.services.session_service import SessionService
from app.services.audit_service import AuditService
from app.services.langchain_service import LangChainService
from app.security.sanitization import sanitize_user_input
from app.config import settings
from app.services.chatwoot_service import ChatwootService
import app.services.interactive_flow_service as flows

logger = logging.getLogger("chatbot-api.api.webhooks")
router = APIRouter()

GATEWAY_URL = "http://whatsapp-gateway:8090"
internal_api_key = settings.INTERNAL_API_KEY

# ─── Rate Limiting ─────────────────────────────────────────────

async def check_rate_limit(redis_client: redis.Redis, session_id: str) -> bool:
    limit = int(settings.RATE_LIMIT_MESSAGES_PER_MINUTE or 20)
    key = f"rate_limit:{session_id}"
    current = await redis_client.get(key)
    if current and int(current) >= limit:
        return False
    async with redis_client.pipeline(transaction=True) as pipe:
        await pipe.incr(key)
        await pipe.expire(key, 60)
        await pipe.execute()
    return True

# ─── Flow State (Redis) ────────────────────────────────────────

async def get_flow_state(redis_client: redis.Redis, phone: str) -> dict:
    raw = await redis_client.get(f"flow_state:{phone}")
    if raw:
        try:
            return json.loads(raw)
        except Exception:
            pass
    return {}

async def set_flow_state(redis_client: redis.Redis, phone: str, state: dict, ttl: int = 600):
    await redis_client.set(f"flow_state:{phone}", json.dumps(state), ex=ttl)

async def clear_flow_state(redis_client: redis.Redis, phone: str):
    await redis_client.delete(f"flow_state:{phone}")

# ─── Save helpers ──────────────────────────────────────────────

async def save_message(db: AsyncSession, conv_id, direction: str, role: str, content: str, msg_id: str = None):
    msg = DBMessage(
        conversation_id=conv_id,
        direction=direction,
        role=role,
        content=content,
        message_type="text",
        external_message_id=msg_id
    )
    db.add(msg)
    await db.commit()

# ─── Send helpers (fire-and-forget) ──────────────────────────

async def _gateway_send_text(phone: str, message: str, phone_number_id: Optional[str] = None, access_token: Optional[str] = None, sync_to_chatwoot: bool = True, instance: Optional[str] = None):
    clean_p = phone.replace("+", "").replace(" ", "").strip()
    norm_msg = (message or "").strip()
    
    # Persistir inmediatamente en PostgreSQL
    try:
        from app.services import interactive_flow_service as flows
        await flows._save_db_message(clean_p, message)
    except Exception as db_err:
        logger.debug(f"Error guardando mensaje en DB en _gateway_send_text: {db_err}")

    # Marcar firmas en Redis para evitar bucles o ecos cruzados entre WhatsApp y Chatwoot
    import hashlib
    sig = hashlib.md5(f"{clean_p}:{norm_msg}".encode()).hexdigest()
    target_instance = instance or "sucursal_centro"
    try:
        import redis.asyncio as aioredis
        import os
        r_url = os.getenv("REDIS_URL", "redis://redis:6379/0")
        rc = aioredis.from_url(r_url)
        await rc.set(f"cw_to_evo:{sig}", "1", ex=180)
        await rc.set(f"bot_sent:{sig}", "1", ex=180)
        await rc.set(f"wa_to_cw:{sig}", "1", ex=180)
        if not instance:
            inst_bytes = await rc.get(f"user_instance:{clean_p}")
            if inst_bytes:
                target_instance = inst_bytes.decode('utf-8') if isinstance(inst_bytes, bytes) else str(inst_bytes)
        await rc.aclose()
    except Exception:
        pass

    # Sincronizar salida del bot con Chatwoot
    if sync_to_chatwoot:
        try:
            chatwoot = ChatwootService()
            if chatwoot.is_configured:
                await chatwoot.post_bot_message(phone, message, phone_number_id)
        except Exception as cw_err:
            logger.error(f"Error sincronizando salida de texto del bot con Chatwoot: {cw_err}")

    # 1. Si está activo Meta Cloud API (token presente), enviar directo por Graph API
    from app.services.interactive_flow_service import _send_meta_text
    if await _send_meta_text(phone, message, phone_number_id=phone_number_id, access_token=access_token):
        return

    # 2. Si viene con credenciales explícitas de Meta Cloud y Gateway
    if phone_number_id and access_token:
        headers = {"X-Internal-API-Key": internal_api_key}
        payload = {"phone": phone, "message": message, "phone_number_id": phone_number_id, "access_token": access_token}
        try:
            async with httpx.AsyncClient() as client:
                gw_resp = await client.post(f"{GATEWAY_URL}/send", json=payload, headers=headers, timeout=10.0)
                if gw_resp.status_code in [200, 201]:
                    return
        except Exception as gw_e:
            logger.debug(f"Gateway Meta Cloud send fallback: {gw_e}")

    # 2. Intentar enviar via Evolution API usando la instancia correspondiente (multilínea QR)
    try:
        async with httpx.AsyncClient() as client:
            evo_resp = await client.post(
                f"http://evolution-api:8080/message/sendText/{target_instance}",
                json={"number": clean_p, "text": message},
                headers={"apikey": "ferreteria_evolution_key_2026"},
                timeout=5.0
            )
            if evo_resp.status_code in [200, 201]:
                try:
                    evo_data = evo_resp.json()
                    evo_id = evo_data.get("key", {}).get("id") if isinstance(evo_data, dict) else None
                    if evo_id:
                        rc = aioredis.from_url(r_url)
                        await rc.set(f"cw_to_evo:{evo_id}", "1", ex=180)
                        await rc.set(f"bot_sent:{evo_id}", "1", ex=180)
                        await rc.aclose()
                except Exception:
                    pass
                return
    except Exception as evo_e:
        logger.debug(f"Evolution send fallback ({target_instance}): {evo_e}")

    # 3. Fallback general al Gateway
    headers = {"X-Internal-API-Key": internal_api_key}
    payload = {"phone": phone, "message": message}
    if phone_number_id:
        payload["phone_number_id"] = phone_number_id
    if access_token:
        payload["access_token"] = access_token
    try:
        async with httpx.AsyncClient() as client:
            await client.post(f"{GATEWAY_URL}/send", json=payload, headers=headers, timeout=10.0)
    except Exception as e:
        logger.error(f"Gateway send_text error: {e}")

async def _gateway_send_media(phone: str, media_type: str, media_url: str, caption: str = "", phone_number_id: Optional[str] = None, access_token: Optional[str] = None, instance: Optional[str] = None):
    # 1. Si está activo Meta Cloud API (token presente), enviar directo por Graph API
    from app.services.interactive_flow_service import _send_meta_text
    if await _send_meta_text(phone, message, phone_number_id=phone_number_id, access_token=access_token):
        return

    # 2. Si viene con credenciales explícitas de Meta Cloud y Gateway
    if phone_number_id and access_token:
        headers = {"X-Internal-API-Key": internal_api_key}
        payload = {"phone": phone, "media_type": media_type, "media_url": media_url, "caption": caption, "phone_number_id": phone_number_id, "access_token": access_token}
        try:
            async with httpx.AsyncClient() as client:
                gw_resp = await client.post(f"{GATEWAY_URL}/send-media", json=payload, headers=headers, timeout=15.0)
                if gw_resp.status_code in [200, 201]:
                    return
        except Exception as gw_e:
            logger.debug(f"Gateway Meta Cloud send media fallback: {gw_e}")

    # 2. Intentar enviar via Evolution API (para WhatsApp QR vinculado multilínea)
    try:
        clean_p = phone.replace("+", "").replace(" ", "").strip()
        target_instance = instance or "sucursal_centro"
        if not instance:
            try:
                import redis.asyncio as aioredis
                import os
                r_url = os.getenv("REDIS_URL", "redis://redis:6379/0")
                rc = aioredis.from_url(r_url)
                inst_bytes = await rc.get(f"user_instance:{clean_p}")
                if inst_bytes:
                    target_instance = inst_bytes.decode('utf-8') if isinstance(inst_bytes, bytes) else str(inst_bytes)
                await rc.aclose()
            except Exception:
                pass

        evo_mediatype = media_type.lower()
        if "audio" in evo_mediatype or "voice" in evo_mediatype:
            evo_mediatype = "audio"
        elif "video" in evo_mediatype:
            evo_mediatype = "video"
        elif "image" in evo_mediatype or "photo" in evo_mediatype:
            evo_mediatype = "image"
        else:
            evo_mediatype = "document"

        async with httpx.AsyncClient() as client:
            if evo_mediatype == "audio":
                audio_resp = await client.post(
                    f"http://evolution-api:8080/message/sendWhatsAppAudio/{target_instance}",
                    json={"number": clean_p, "audio": media_url},
                    headers={"apikey": "ferreteria_evolution_key_2026"},
                    timeout=20.0
                )
                if audio_resp.status_code in [200, 201]:
                    return

            evo_payload = {
                "number": clean_p,
                "mediatype": evo_mediatype,
                "media": media_url,
                "caption": caption or ""
            }
            evo_resp = await client.post(
                f"http://evolution-api:8080/message/sendMedia/{target_instance}",
                json=evo_payload,
                headers={"apikey": "ferreteria_evolution_key_2026"},
                timeout=20.0
            )
            if evo_resp.status_code in [200, 201]:
                return
    except Exception as evo_e:
        logger.error(f"Evolution send media error ({target_instance}): {evo_e}")

    headers = {"X-Internal-API-Key": internal_api_key}
    payload = {
        "phone": phone,
        "media_type": media_type,
        "media_url": media_url,
        "caption": caption
    }
    if phone_number_id:
        payload["phone_number_id"] = phone_number_id
    if access_token:
        payload["access_token"] = access_token
    try:
        async with httpx.AsyncClient() as client:
            await client.post(f"{GATEWAY_URL}/send/media", json=payload, headers=headers, timeout=15.0)
    except Exception as e:
        logger.error(f"Gateway send_media error: {e}")

# ─── NOTIFICACIÓN DE LLAMADAS A CHATWOOT ───────────────────────

async def notify_chatwoot_call_event(phone: str, call_status: str, is_video: bool = False, inbox_id: Optional[int] = None):
    """Registra llamadas entrantes de WhatsApp en Chatwoot con nota privada y etiquetas."""
    try:
        cw = ChatwootService()
        if not cw.is_configured():
            return
        clean_p = phone.replace("+", "").strip()
        contact_id = await cw.get_or_create_contact(f"+{clean_p}", f"Cliente +{clean_p}", inbox_id=inbox_id)
        if not contact_id:
            return
        conv_id = await cw.get_or_create_conversation(contact_id, inbox_id=inbox_id)
        if not conv_id:
            return
        
        tipo_llamada = "Videollamada" if is_video else "Llamada de Voz"
        note_content = (
            f"📞 *REGISTRO DE LLAMADA WHATSAPP*\n"
            f"━━━━━━━━━━━━━━━━━━━━━━━━━\n"
            f"• *Tipo:* {tipo_llamada}\n"
            f"• *Estado:* {call_status.upper()} (Desatendida / No contestada)\n"
            f"• *Número:* +{clean_p}\n"
            f"• *Hora:* {datetime.now().strftime('%H:%M:%S (%d/%m/%Y)')}\n"
            f"• *Acción Automática:* Se despachó mensaje de contingencia por chat para rescatar la atención."
        )
        await cw.post_message(conv_id, note_content, is_private=True)
        await cw.add_conversation_labels(conv_id, ["llamada-whatsapp", "llamada-desatendida"])
        await cw.set_conversation_custom_attributes(conv_id, {
            "ultima_llamada_estado": call_status,
            "llamada_desatendida": True
        })
    except Exception as e:
        logger.error(f"Error registrando llamada en Chatwoot: {e}")

# ─── MAIN WEBHOOK ──────────────────────────────────────────────

@router.get("/webhooks/whatsapp")
async def verify_meta_webhook(request: Request):
    """
    Verificación del webhook oficial de Meta WhatsApp Cloud API.
    Meta envía un GET con hub.mode, hub.verify_token y hub.challenge.
    """
    params = request.query_params
    mode = params.get("hub.mode")
    token = params.get("hub.verify_token")
    challenge = params.get("hub.challenge")

    expected_token = getattr(settings, "WHATSAPP_VERIFY_TOKEN", "ferreteria_token_seguro_2026") or "ferreteria_token_seguro_2026"
    logger.info(f"Meta webhook verification attempt: mode={mode}, token_matches={token == expected_token}")

    if mode == "subscribe" and token == expected_token:
        logger.info(f"Meta webhook verificado con éxito. Respondiendo challenge={challenge}")
        return PlainTextResponse(content=challenge, status_code=200)
    
    logger.warning("Verificación de webhook de Meta rechazada: token inválido")
    return PlainTextResponse(content="Forbidden", status_code=403)

@router.post("/webhooks/whatsapp")
async def receive_incoming_message(
    raw_payload: Dict[str, Any] = Body(...),
    db: AsyncSession = Depends(get_db_session),
    redis_client: redis.Redis = Depends(get_redis)
):
    session_service = SessionService(db, redis_client)
    ai_service = LangChainService()

    # ── 0. PARSER META CLOUD API OFICIAL (Formato entry / changes / messages) ──
    if "entry" in raw_payload and isinstance(raw_payload["entry"], list):
        for entry_item in raw_payload["entry"]:
            for change in entry_item.get("changes", []):
                val = change.get("value", {})
                
                # Ignorar notificaciones de entrega/lectura (statuses)
                if "statuses" in val and not val.get("messages"):
                    logger.debug("Meta status update (delivered/read/sent) ignorado")
                    return {"status": "meta_status_ignored"}
                
                messages = val.get("messages", [])
                if not messages:
                    return {"status": "meta_no_messages"}
                
                msg = messages[0]
                phone = str(msg.get("from", "")).replace("+", "").replace(" ", "").strip()
                msg_id = msg.get("id")
                meta_data = val.get("metadata", {})
                phone_number_id = meta_data.get("phone_number_id", settings.WHATSAPP_PHONE_NUMBER_ID or "1508804275641424")
                
                extracted_text = ""
                interactive_id = ""
                msg_type = msg.get("type", "text")
                
                if msg_type == "text":
                    extracted_text = msg.get("text", {}).get("body", "")
                elif msg_type == "interactive":
                    inter_obj = msg.get("interactive", {})
                    i_type = inter_obj.get("type")
                    if i_type == "button_reply":
                        btn_reply = inter_obj.get("button_reply", {})
                        interactive_id = btn_reply.get("id", "")
                        extracted_text = btn_reply.get("title", "") or interactive_id
                    elif i_type == "list_reply":
                        list_reply = inter_obj.get("list_reply", {})
                        interactive_id = list_reply.get("id", "")
                        extracted_text = list_reply.get("title", "") or interactive_id
                    elif i_type == "nfm_reply":
                        flow_resp = inter_obj.get("nfm_reply", {}).get("response_json", "{}")
                        extracted_text = flow_resp
                        interactive_id = "flow_completed"
                elif msg_type == "button":
                    btn_obj = msg.get("button", {})
                    extracted_text = btn_obj.get("text", "")
                    interactive_id = btn_obj.get("payload", "") or extracted_text
                
                # Mapear botones de plantilla o texto directo como "Ver Catálogo", "Hablar con Asistente", etc.
                if not interactive_id and extracted_text:
                    norm_e = extracted_text.lower().strip()
                    if any(w in norm_e for w in ["asistente", "bot", "ia", "hablar con asistente", "asesoria"]):
                        interactive_id = "flow_asistente"
                    elif any(w in norm_e for w in ["catálogo", "catalogo", "producto", "tienda", "proforma", "cotiz"]):
                        interactive_id = "flow_catalogo"
                    elif any(w in norm_e for w in ["asesor", "humano", "persona", "sucursal"]):
                        interactive_id = "flow_asesor"
                    elif "carrito" in norm_e:
                        interactive_id = "cart_view"
                
                metadata = {
                    "provider": "meta",
                    "phone_number_id": phone_number_id,
                    "meta_msg_id": msg_id
                }
                if interactive_id:
                    metadata["interactive_id"] = interactive_id
                
                raw_payload = {
                    "phone": phone,
                    "message": extracted_text or (f"[Acción: {interactive_id}]" if interactive_id else "Hola"),
                    "message_id": msg_id,
                    "metadata": metadata
                }
                break

    # ── 1. GESTIÓN Y AUDITORÍA DE LLAMADAS (AUDIO / VIDEO) ──
    event_name = str(raw_payload.get("event") or "").lower()
    if event_name in ["messages.update", "messages_update", "message.update"]:
        logger.debug(f"Evento de actualización de estado ignorado: {event_name}")
        return {"status": "ignored_message_update"}

    # Extraer ID del mensaje para deduplicación atómica inmediata
    msg_id_val = None
    if "data" in raw_payload and isinstance(raw_payload["data"], dict):
        msg_id_val = raw_payload["data"].get("key", {}).get("id")
    elif "key" in raw_payload and isinstance(raw_payload["key"], dict):
        msg_id_val = raw_payload["key"].get("id")
    elif "message_id" in raw_payload:
        msg_id_val = raw_payload.get("message_id")
    
    if msg_id_val:
        is_new_webhook = await redis_client.set(f"evo_msg_seen:{msg_id_val}", "1", ex=300, nx=True)
        if not is_new_webhook:
            logger.info(f"Webhook duplicado ignorado de inmediato: {msg_id_val}")
            return {"status": "duplicate_webhook"}

    if "call" in event_name or raw_payload.get("event") in ["CALL", "call", "CALL_UPSERT"]:
        call_items = raw_payload.get("data", [])
        if isinstance(call_items, dict):
            call_items = [call_items]
        
        for item in (call_items if isinstance(call_items, list) else []):
            caller_jid = item.get("from") or item.get("caller") or item.get("id", "")
            caller_phone = caller_jid.split("@")[0].replace("+", "").strip()
            call_status = str(item.get("status") or "missed").lower()
            is_video = bool(item.get("isVideo", False))
            
            await redis_client.hincrby("metrics:calls", "total_calls", 1)
            await redis_client.hincrby("metrics:calls", f"status:{call_status}", 1)
            
            call_log_entry = {
                "phone": f"+{caller_phone}" if caller_phone else "Desconocido",
                "status": call_status,
                "is_video": is_video,
                "timestamp": datetime.now().strftime("%Y-%m-%d %H:%M:%S")
            }
            await redis_client.lpush("metrics:calls:recent", json.dumps(call_log_entry))
            await redis_client.ltrim("metrics:calls:recent", 0, 99)
            
            if call_status in ["timeout", "reject", "missed", "terminate", "offer"] and caller_phone:
                await notify_chatwoot_call_event(caller_phone, call_status, is_video)
                try:
                    recovery_text = (
                        "Hola 👋, registramos tu intento de llamada por WhatsApp.\n\n"
                        "En este momento nuestros asesores comerciales están gestionando pedidos en línea por este chat. "
                        "¿En qué producto, cotización o disponibilidad de Ferretería te podemos ayudar hoy?"
                    )
                    await send_message_helper(caller_phone, recovery_text, redis_client=redis_client)
                    await redis_client.hincrby("metrics:calls", "auto_recovered", 1)
                except Exception as snd_e:
                    logger.error(f"Error enviando mensaje de rescate de llamada: {snd_e}")
                    
        return {"status": "call_event_processed"}

    # Detectar formato: Evolution API v2 vs Gateway / Test Mock
    if "data" in raw_payload and isinstance(raw_payload["data"], dict) and "key" in raw_payload["data"]:
        data = raw_payload["data"]
        key = data.get("key", {})
            
        remote_jid = key.get("remoteJid", "")
        # Filtrar grupos de WhatsApp para no distorsionar métricas de conversión y tiempos de respuesta
        if "@g.us" in remote_jid:
            try:
                await redis_client.hincrby("metrics:groups_summary", "total_group_messages", 1)
                await redis_client.hincrby("metrics:groups_active", remote_jid, 1)
            except Exception:
                pass
            return {"status": "ignored_group", "reason": "group_filtered_to_preserve_sla"}
            
        # Resolver teléfono real (WhatsApp @lid vs número estándar)
        remote_jid_alt = key.get("remoteJidAlt", "") or data.get("remoteJidAlt", "")
        participant = key.get("participant", "") or data.get("participant", "")
        target_jid = remote_jid

        if "@lid" in target_jid:
            if remote_jid_alt and "@s.whatsapp.net" in remote_jid_alt:
                target_jid = remote_jid_alt
            elif participant and "@s.whatsapp.net" in participant:
                target_jid = participant
            else:
                lid_clean = target_jid.split("@")[0].split(":")[0]
                cached_p = await redis_client.get(f"lid_map:{lid_clean}")
                if cached_p:
                    target_jid = f"{cached_p.decode('utf-8') if isinstance(cached_p, bytes) else str(cached_p)}@s.whatsapp.net"
                else:
                    try:
                        import asyncpg
                        conn = await asyncpg.connect("postgresql://chatbot:change_me@postgres:5432/evolution")
                        row = await conn.fetchrow('SELECT "remoteJid" FROM "IsOnWhatsapp" WHERE "jidOptions" LIKE $1 LIMIT 1', f"%{lid_clean}%")
                        if not row:
                            row = await conn.fetchrow('SELECT "remoteJid" FROM "Contact" WHERE "remoteJid" LIKE $1 LIMIT 1', f"%{lid_clean}%")
                        await conn.close()
                        if row and row['remoteJid'] and "@s.whatsapp.net" in row['remoteJid']:
                            target_jid = row['remoteJid']
                            await redis_client.set(f"lid_map:{lid_clean}", target_jid.split("@")[0], ex=86400 * 7)
                    except Exception as db_e:
                        logger.debug(f"Error resolviendo lid en DB: {db_e}")

        phone = target_jid.split("@")[0].replace("+", "").replace(" ", "").strip()
        if not phone or phone in ["status", "0"]:
            return {"status": "ignored_no_phone"}

        # Guardar en caché mapeo lid -> teléfono real
        if "@lid" in remote_jid and phone:
            lid_c = remote_jid.split("@")[0].split(":")[0]
            await redis_client.set(f"lid_map:{lid_c}", phone, ex=86400 * 7)

        # Guardar instancia de procedencia para routing multilínea (25 números)
        curr_instance = raw_payload.get("instance") or "sucursal_centro"
        await redis_client.set(f"user_instance:{phone}", curr_instance, ex=86400 * 30)

        msg_obj = data.get("message", {}) or {}
        extracted_text = ""
        interactive_id = ""
        media_type = None
        media_mimetype = None
        media_filename = None
        
        if "conversation" in msg_obj and msg_obj["conversation"]:
            extracted_text = str(msg_obj["conversation"])
        elif "extendedTextMessage" in msg_obj and isinstance(msg_obj["extendedTextMessage"], dict):
            extracted_text = str(msg_obj["extendedTextMessage"].get("text", ""))
        elif "imageMessage" in msg_obj:
            media_type = "image"
            img_info = msg_obj["imageMessage"]
            extracted_text = img_info.get("caption") or "📷 [Foto / Imagen recibida]"
            media_mimetype = img_info.get("mimetype", "image/jpeg")
            media_filename = "imagen.jpg"
        elif "videoMessage" in msg_obj:
            media_type = "video"
            vid_info = msg_obj["videoMessage"]
            extracted_text = vid_info.get("caption") or "🎥 [Video recibido]"
            media_mimetype = vid_info.get("mimetype", "video/mp4")
            media_filename = "video.mp4"
        elif "audioMessage" in msg_obj:
            media_type = "audio"
            aud_info = msg_obj["audioMessage"]
            extracted_text = "🎙️ [Mensaje de voz / Audio recibido]"
            media_mimetype = aud_info.get("mimetype", "audio/ogg")
            media_filename = "audio.ogg"
        elif "documentMessage" in msg_obj:
            media_type = "document"
            doc_info = msg_obj["documentMessage"]
            media_filename = doc_info.get("fileName", "documento.pdf")
            extracted_text = doc_info.get("caption") or f"📄 [Documento recibido: {media_filename}]"
            media_mimetype = doc_info.get("mimetype", "application/pdf")
        elif "buttonsResponseMessage" in msg_obj:
            interactive_id = msg_obj["buttonsResponseMessage"].get("selectedButtonId", "")
            extracted_text = msg_obj["buttonsResponseMessage"].get("selectedDisplayText", interactive_id)
        elif "listResponseMessage" in msg_obj:
            single = msg_obj["listResponseMessage"].get("singleSelectReply", {})
            interactive_id = single.get("selectedRowId", "")
            extracted_text = msg_obj["listResponseMessage"].get("title", interactive_id)
        elif "templateButtonReplyMessage" in msg_obj:
            interactive_id = msg_obj["templateButtonReplyMessage"].get("selectedId", "")
            extracted_text = msg_obj["templateButtonReplyMessage"].get("selectedDisplayText", interactive_id)
            
        if not extracted_text and not interactive_id and not media_type:
            return {"status": "ignored_unsupported_type"}
            
        metadata = {
            "provider": "evolution",
            "push_name": data.get("pushName", ""),
            "instance": curr_instance
        }
        if curr_instance == "bonilla_1085":
            metadata["phone_number_id"] = "593992451085"
            metadata["inbox_id"] = 151924
        elif curr_instance == "sucursal_centro":
            metadata["phone_number_id"] = "593988921136"
            metadata["inbox_id"] = 150556
        if media_type:
            metadata["media_type"] = media_type
            metadata["media_mimetype"] = media_mimetype
            metadata["media_filename"] = media_filename
            metadata["key"] = key
            metadata["raw_data"] = data
            media_b64 = data.get("base64") or msg_obj.get("base64")
            if not media_b64:
                for mkey in ["imageMessage", "audioMessage", "videoMessage", "documentMessage"]:
                    if mkey in msg_obj and isinstance(msg_obj[mkey], dict):
                        media_b64 = msg_obj[mkey].get("base64")
                        if media_b64:
                            break
            if media_b64:
                metadata["base64"] = media_b64
        if interactive_id:
            metadata["interactive_id"] = interactive_id

        # Sincronización viceversa: Mensajes salientes desde WhatsApp Móvil o WhatsApp Web
        if key.get("fromMe", False):
            import hashlib
            norm_text = (extracted_text or "").strip()
            msg_sig = hashlib.md5(f"{phone}:{norm_text}".encode()).hexdigest()
            
            # Si fue originado por Chatwoot o el bot, ignorar eco
            if (await redis_client.get(f"cw_to_evo:{msg_sig}") or 
                (msg_id_val and await redis_client.get(f"cw_to_evo:{msg_id_val}")) or
                await redis_client.get(f"bot_sent:{msg_sig}") or
                (msg_id_val and await redis_client.get(f"bot_sent:{msg_id_val}"))):
                logger.info(f"Mensaje saliente confirmado del bot/Chatwoot (eco descartado): {msg_id_val}")
                return {"status": "ignored_echo_bot"}

            logger.info(f"Mensaje saliente manual detectado desde WhatsApp ({phone}): {extracted_text[:50]}")
            # Registrar para que cuando Chatwoot emita su webhook no lo devuelva a WhatsApp
            await redis_client.set(f"wa_to_cw:{msg_sig}", "1", ex=60)
            if msg_id_val:
                await redis_client.set(f"wa_to_cw:{msg_id_val}", "1", ex=60)

            chatwoot = ChatwootService()
            if chatwoot.is_configured:
                try:
                    inbox_id = None
                    mapping = settings.whatsapp_inbox_mapping or {}
                    cw_contact_id = await chatwoot.get_or_create_contact(phone, f"Cliente +{phone}", inbox_id=inbox_id)
                    if cw_contact_id:
                        cw_conv_id = await chatwoot.get_or_create_conversation(cw_contact_id, inbox_id=inbox_id)
                        if cw_conv_id:
                            has_up = False
                            if media_type:
                                try:
                                    b64_raw = metadata.get("base64")
                                    if not b64_raw and key:
                                        async with httpx.AsyncClient() as client:
                                            b64_resp = await client.post(
                                                f"http://evolution-api:8080/chat/getBase64FromMediaMessage/{curr_instance}",
                                                json={"message": {"key": key}, "convertToMp4": False},
                                                headers={"apikey": "ferreteria_evolution_key_2026"},
                                                timeout=15.0
                                            )
                                            if b64_resp.status_code == 200:
                                                b64_raw = b64_resp.json().get("base64", "")
                                    if b64_raw:
                                        if "," in b64_raw:
                                            b64_raw = b64_raw.split(",", 1)[1]
                                        import base64
                                        f_bytes = base64.b64decode(b64_raw)
                                        f_name = metadata.get("media_filename") or f"adjunto_{msg_id_val}"
                                        f_mime = metadata.get("media_mimetype") or "application/octet-stream"
                                        has_up = await chatwoot.post_message_with_attachment(
                                            conversation_id=cw_conv_id,
                                            content=extracted_text if extracted_text not in ["📷 [Foto / Imagen recibida]", "🎥 [Video recibido]", "🎙️ [Mensaje de voz / Audio recibido]"] else "",
                                            file_bytes=f_bytes,
                                            filename=f_name,
                                            mimetype=f_mime,
                                            message_type="outgoing"
                                        )
                                except Exception as m_err:
                                    logger.error(f"Error procesando adjunto manual para Chatwoot: {m_err}")

                            if not has_up and extracted_text:
                                await chatwoot.post_message(cw_conv_id, extracted_text, message_type="outgoing")

                            # Registrar como conversación atendida por humano
                            try:
                                conv = await session_service.get_or_create_conversation(phone, provider="evolution")
                                conv.status = "human_active"
                                db.add(conv)
                                from app.db.tables import Message as DBMessage
                                db_msg = DBMessage(
                                    conversation_id=conv.id,
                                    direction="outbound",
                                    role="seller",
                                    content=extracted_text,
                                    message_type="text"
                                )
                                db.add(db_msg)
                                await db.commit()
                            except Exception as db_save_err:
                                logger.debug(f"Error guardando mensaje manual localmente: {db_save_err}")
                except Exception as cw_sync_err:
                    logger.error(f"Error sincronizando salida manual a Chatwoot: {cw_sync_err}")

            return {"status": "outbound_manual_synced_to_chatwoot"}
            
        payload = IncomingWhatsAppMessage(
            phone=phone,
            message=extracted_text,
            message_id=key.get("id"),
            metadata=metadata
        )
    else:
        # Formato Gateway estándar / Simulator / Pytest
        if not raw_payload.get("phone") or not raw_payload.get("message"):
            return {"status": "ignored_invalid_payload"}
        payload = IncomingWhatsAppMessage(**raw_payload)

    dest_phone_number_id = payload.metadata.get("phone_number_id")
    session_id = session_service.derive_session_id(payload.phone, dest_phone_number_id)
    logger.info(f"Message from {payload.phone} (phone_number_id: {dest_phone_number_id}) → session {session_id}")

    # Rate limit
    if not await check_rate_limit(redis_client, session_id):
        raise HTTPException(status_code=429, detail="Límite de mensajes excedido.")

    # Get or create conversation
    conv = await session_service.get_or_create_conversation(
        payload.phone, provider=payload.metadata.get("provider", "mock"), phone_number_id=dest_phone_number_id
    )

    # Cache phone hash
    phone_hash = session_service.derive_phone_hash(payload.phone)
    await redis_client.set(f"phone_map:{phone_hash}", payload.phone)

    # Idempotency check
    if payload.message_id:
        msg_id_key = f"msg_id:{payload.message_id}"
        if await redis_client.get(msg_id_key):
            return {"status": "duplicate"}
        await redis_client.set(msg_id_key, "1", ex=3600)

    sanitized = sanitize_user_input(payload.message)
    clean_p = payload.phone.replace("+", "").replace(" ", "").strip()

    # Control anti-ráfaga: descartar mensajes entrantes idénticos recibidos en ráfaga (menos de 4s)
    if sanitized:
        import hashlib
        in_sig = hashlib.md5(f"{clean_p}:{sanitized.strip()}".encode()).hexdigest()
        is_new_in = await redis_client.set(f"inbound_sig:{in_sig}", "1", ex=2, nx=True)
        if not is_new_in:
            logger.info(f"Mensaje entrante idéntico recibido en ráfaga (descartado): {clean_p} -> {sanitized[:30]}")
            return {"status": "ignored_inbound_burst"}

    # ── Registrar métricas de mensajes entrantes y tiempo de espera para FRT ──
    try:
        import time
        await redis_client.incr("metrics:inbound_messages")
        clean_p = payload.phone.replace("+", "").replace(" ", "").strip()
        await redis_client.set(f"cust_wait_ts:{clean_p}", int(time.time()), nx=True, ex=86400)

        in_mtype = payload.metadata.get("media_type")
        if in_mtype == "image":
            await redis_client.incr("metrics:images")
        elif in_mtype == "audio":
            await redis_client.incr("metrics:audios")
        elif in_mtype == "video":
            await redis_client.incr("metrics:videos")
        elif in_mtype == "document":
            await redis_client.incr("metrics:documents")
    except Exception as met_err:
        logger.debug(f"Error registrando métricas entrantes: {met_err}")

    # ── Sincronizar mensaje entrante con Chatwoot (desde el inicio) ──
    chatwoot = ChatwootService()
    cw_conv_id = None
    if chatwoot.is_configured:
        try:
            inbox_id = payload.metadata.get("inbox_id")
            if not inbox_id:
                mapping = settings.whatsapp_inbox_mapping or {}
                if dest_phone_number_id and dest_phone_number_id in mapping:
                    inbox_id = mapping[dest_phone_number_id].get("inbox_id")
            
            cw_contact_id = await chatwoot.get_or_create_contact(payload.phone, f"Cliente +{payload.phone}", inbox_id=inbox_id)
            if cw_contact_id:
                cw_conv_id = await chatwoot.get_or_create_conversation(cw_contact_id, inbox_id=inbox_id)
                if cw_conv_id:
                    media_type = payload.metadata.get("media_type")
                    msg_key = payload.metadata.get("key")
                    has_uploaded_media = False
                    if media_type:
                        try:
                            b64_raw = payload.metadata.get("base64")
                            if not b64_raw and msg_key:
                                # Descargar archivo multimedia desde Evolution API pasando exactamente key
                                async with httpx.AsyncClient() as client:
                                    inst = payload.metadata.get("instance", "sucursal_centro")
                                    b64_resp = await client.post(
                                        f"http://evolution-api:8080/chat/getBase64FromMediaMessage/{inst}",
                                        json={"message": {"key": msg_key}, "convertToMp4": False},
                                        headers={"apikey": "ferreteria_evolution_key_2026"},
                                        timeout=15.0
                                    )
                                    if b64_resp.status_code == 200:
                                        b64_raw = b64_resp.json().get("base64", "")
                            
                            if b64_raw:
                                if "," in b64_raw:
                                    b64_raw = b64_raw.split(",", 1)[1]
                                import base64
                                f_bytes = base64.b64decode(b64_raw)
                                f_name = payload.metadata.get("media_filename") or f"adjunto_{payload.message_id}"
                                f_mime = payload.metadata.get("media_mimetype") or "application/octet-stream"
                                has_uploaded_media = await chatwoot.post_message_with_attachment(
                                    conversation_id=cw_conv_id,
                                    content=sanitized if sanitized not in ["📷 [Foto / Imagen recibida]", "🎥 [Video recibido]", "🎙️ [Mensaje de voz / Audio recibido]"] else "",
                                    file_bytes=f_bytes,
                                    filename=f_name,
                                    mimetype=f_mime,
                                    message_type="incoming"
                                )
                        except Exception as m_err:
                            logger.error(f"Error procesando adjunto para Chatwoot: {m_err}")

                    if not has_uploaded_media:
                        await chatwoot.post_message(cw_conv_id, sanitized, message_type="incoming")

                    # Mantener abierta y visible la conversación en Chatwoot
                    await chatwoot.update_conversation_status(cw_conv_id, "open")

                    # Actualizar atributos personalizados y etiquetas en tiempo real en Chatwoot
                    try:
                        cust_attrs = {}
                        labels = []
                        if media_type:
                            cust_attrs["adjuntos_recibidos"] = f"Archivo {media_type.capitalize()}"
                            labels.append(f"adjunto-{media_type}")

                        clean_lower = sanitized.lower()
                        if any(k in clean_lower for k in ["herramienta", "herramientas", "taladro", "amoladora", "makita", "dewalt", "stanley", "truper", "sierra"]):
                            cust_attrs["flujo_actual"] = "Herramientas"
                            labels.append("herramientas")
                            if "makita" in clean_lower:
                                cust_attrs["producto_interes"] = "Makita"
                            elif "dewalt" in clean_lower:
                                cust_attrs["producto_interes"] = "DeWalt"
                            elif "stanley" in clean_lower:
                                cust_attrs["producto_interes"] = "Stanley"
                        elif any(k in clean_lower for k in ["cemento", "varilla", "varillas", "adelca", "holcim", "selvalegre", "arena", "construccion", "construcción"]):
                            cust_attrs["flujo_actual"] = "Materiales de Construcción"
                            cust_attrs["producto_interes"] = "Construcción y Varillas"
                            labels.append("construccion")
                        elif any(k in clean_lower for k in ["pintura", "pinturas", "esmalte", "latex", "látex", "vinilac"]):
                            cust_attrs["flujo_actual"] = "Pinturas y Acabados"
                            labels.append("pinturas")
                        elif any(k in clean_lower for k in ["tubo", "tubos", "pvc", "plastigama", "griferia", "grifería", "plomeria", "plomería", "briggs"]):
                            cust_attrs["flujo_actual"] = "Plomería"
                            labels.append("plomeria")
                        elif any(k in clean_lower for k in ["cable", "cables", "breaker", "tomacorriente", "indeco", "schneider", "electricidad"]):
                            cust_attrs["flujo_actual"] = "Electricidad"
                            labels.append("electricidad")
                        elif any(k in clean_lower for k in ["pedido", "cast-", "op-", "so-", "#so-", "rastreo", "orden", "catalogo", "catálogo", "carrito", "comprar", "cotizar"]):
                            cust_attrs["flujo_actual"] = "Pedido y Catálogo Web"
                            labels.append("pedido-web")
                        elif any(k in clean_lower for k in ["asesor", "asesora", "humano", "agente", "atencion", "atención", "persona", "ayuda"]):
                            cust_attrs["flujo_actual"] = "Asesor Humano"
                            labels.append("asesor-humano")

                        if cust_attrs:
                            await chatwoot.set_conversation_custom_attributes(cw_conv_id, cust_attrs)
                        if labels:
                            await chatwoot.add_conversation_labels(cw_conv_id, labels)
                    except Exception as meta_cw_err:
                        logger.debug(f"Error actualizando custom_attributes en Chatwoot: {meta_cw_err}")
        except Exception as cw_err:
            logger.error(f"Error sincronizando mensaje entrante con Chatwoot: {cw_err}")

    # ── Modo Chatbot AutoEcuador Motors Activo ──
    BOT_ENABLED = True
    if not BOT_ENABLED:
        await save_message(db, conv.id, "inbound", "user", sanitized, payload.message_id)
        logger.info(f"Modo Chatwoot activo (Bot pausado). Mensaje recibido de {payload.phone}: {sanitized}")
        return {"status": "chatwoot_direct_mode"}

    # ── 1. Active Handoff Lock ─────────────────────────────────
    clean_check = sanitized.lower().strip()
    reset_keywords = ["hola", "buenas", "buenos dias", "buenas tardes", "buenas noches", "menu", "menú", "inicio", "start", "bot", "reiniciar"]

    # Auto-expiración de atención humana tras inactividad prolongada (12 horas)
    is_handoff_expired = False
    if conv.status in ["waiting_agent", "assigned", "human_active", "handed_over"] and conv.last_activity_at:
        try:
            from datetime import datetime, timezone
            now_dt = datetime.now(timezone.utc)
            last_dt = conv.last_activity_at
            if last_dt.tzinfo is None:
                last_dt = last_dt.replace(tzinfo=timezone.utc)
            if (now_dt - last_dt).total_seconds() > 43200:  # 12 horas de inactividad
                is_handoff_expired = True
                logger.info(f"Atención humana expirada tras 12h de inactividad ({conv.phone_hash}). Reactivando bot como capa 1.")
        except Exception as ex_err:
            logger.debug(f"Error calculando expiración de handoff: {ex_err}")

    if is_handoff_expired or any(clean_check.startswith(kw) or clean_check == kw for kw in reset_keywords):
        conv.status = "bot_active"
        await db.commit()
    elif conv.status in ["waiting_agent", "assigned", "human_active", "handed_over"]:
        await save_message(db, conv.id, "inbound", "user", sanitized, payload.message_id)
        event = {"type": "new_message", "data": {"conversation_id": str(conv.id), "direction": "inbound", "role": "user", "content": sanitized}}
        await redis_client.publish("seller_updates", json.dumps(event))

        if conv.status == "waiting_agent":
            reply = "Tu solicitud sigue en espera. ✋ Pronto un asesor te atenderá. Gracias por tu paciencia."
            target_access_token = None
            mapping = settings.whatsapp_inbox_mapping or {}
            if dest_phone_number_id and dest_phone_number_id in mapping:
                target_access_token = mapping[dest_phone_number_id].get("access_token")
            await _gateway_send_text(payload.phone, reply, phone_number_id=dest_phone_number_id, access_token=target_access_token)
            await save_message(db, conv.id, "outbound", "assistant", reply)
        return {"status": "handoff_bypass"}

    # ── 2. Interactive Reply Routing ───────────────────────────
    interactive_id = payload.metadata.get("interactive_id", "")
    clean_p = payload.phone.replace("+", "").replace(" ", "").strip()
    
    # 2.1 Mapeo Dinámico de Opciones Numeradas (1, 2, 3) o Títulos de Botones
    if not interactive_id and sanitized:
        stripped_input = sanitized.strip().rstrip(".")
        # A. Verificar si digitó el número de una opción interactiva previa
        dyn_act = await redis_client.get(f"btn_opt:{clean_p}:{stripped_input}")
        if dyn_act:
            interactive_id = dyn_act.decode('utf-8') if isinstance(dyn_act, bytes) else str(dyn_act)
            logger.info(f"Opción numérica mapeada a interactive_id: {sanitized} -> {interactive_id}")
            await redis_client.delete(f"btn_opt:{clean_p}:{stripped_input}")
        else:
            # B. Verificar si digitó el texto del botón (ej: 'más preguntas', 'hablar con asesor')
            dyn_act_title = await redis_client.get(f"btn_title:{clean_p}:{sanitized.lower().strip()}")
            if dyn_act_title:
                interactive_id = dyn_act_title.decode('utf-8') if isinstance(dyn_act_title, bytes) else str(dyn_act_title)
                logger.info(f"Título mapeado a interactive_id: {sanitized} -> {interactive_id}")

        # C. Detección directa de palabras clave de los flujos principales
        if not interactive_id and sanitized:
            low_s = sanitized.lower().strip()
            if any(w in low_s for w in ["seguimiento", "rastrear", "mi pedido", "estado pedido", "entregas"]):
                interactive_id = "flow_seguimiento"
            elif any(w in low_s for w in ["cartera", "mis compras", "mis ventas", "saldo", "facturas"]):
                interactive_id = "flow_cartera"
            elif any(w in low_s for w in ["asistente", "bot", "ia", "hablar con asistente", "asesoria", "asesor virtual"]):
                interactive_id = "flow_asistente"
            elif any(w in low_s for w in ["catalogo", "catálogo", "ver catalogo", "ver catálogo", "productos", "precios", "tienda"]):
                interactive_id = "flow_catalogo"
            elif any(w in low_s for w in ["carrito", "mi carrito", "ver carrito", "bolsa"]):
                interactive_id = "cart_view"
            elif any(w in low_s for w in ["preguntas", "pregunta", "faq", "dudas"]):
                interactive_id = "flow_faq"
            elif any(w in low_s for w in ["asesor", "asesora", "humano", "agente", "hablar con asesor"]):
                interactive_id = "flow_asesor"
            elif any(w in low_s for w in ["pagar", "ir a pagar", "comprar", "checkout"]):
                interactive_id = "checkout_start"
            elif any(w in low_s for w in ["cancelar", "vaciar", "cancelar pedido"]):
                interactive_id = "cart_clear"
            elif any(w in low_s for w in ["atras", "atrás", "anterior", "volver"]):
                interactive_id = "nav_atras"
            elif any(w in low_s for w in ["inicio", "menu", "menú"]):
                interactive_id = "menu_inicio"

    if interactive_id:
        logger.info(f"Interactive reply: id={interactive_id} text={sanitized}")
        await save_message(db, conv.id, "inbound", "user", sanitized, payload.message_id)

        # ── Navegación: Inicio / Menú Principal
        if interactive_id in ["nav_inicio", "menu_inicio", "menu_main"]:
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_welcome_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            await save_message(db, conv.id, "outbound", "assistant", "Menú principal enviado")
            return {"status": "processed"}

        # ── Navegación: Atrás (Menú anterior)
        if interactive_id in ["nav_atras", "back", "anterior"]:
            prev = await redis_client.get(f"prev_menu:{clean_p}")
            prev_str = prev.decode('utf-8') if isinstance(prev, bytes) else str(prev) if prev else "menu_inicio"
            if prev_str == "flow_faq":
                await flows.send_faq_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            elif prev_str == "cart_view":
                from app.services import in_chat_cart_service as in_chat_cart
                await in_chat_cart.send_cart_view(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            else:
                await flows.send_welcome_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Vaciar / Cancelar Pedido
        if interactive_id == "cart_clear":
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.clear_cart(redis_client, payload.phone)
            cancel_msg = (
                "❌ *Pedido cancelado con éxito.* 🦫\n\n"
                "Se ha vaciado tu carrito de compras. ¿Qué te gustaría hacer ahora?"
            )
            cancel_buttons = [
                {"id": "flow_catalogo", "title": "🛍️ Ver Catálogo"},
                {"id": "menu_inicio",   "title": "🏠 Volver al Inicio"}
            ]
            await flows._send_buttons(
                phone=payload.phone,
                body=cancel_msg,
                buttons=cancel_buttons,
                header="🛠️ Ferretería Castor",
                footer="Selecciona una opción",
                internal_key=internal_key,
                phone_number_id=dest_phone_number_id
            )
            return {"status": "processed"}

        # ── Menú de Categorías de Ferretería
        if interactive_id in ["flow_categorias", "auto_menu_vehiculos"]:
            await clear_flow_state(redis_client, payload.phone)
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_categories_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            await save_message(db, conv.id, "outbound", "assistant", "Categorías de ferretería enviadas")
            return {"status": "processed"}

        # ── Horarios y Sucursales
        if interactive_id in ["flow_horarios", "auto_horarios"]:
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_faq_answer(payload.phone, "faq_horarios", internal_api_key, phone_number_id=dest_phone_number_id)
            await save_message(db, conv.id, "outbound", "assistant", "Horarios y sucursales enviados")
            return {"status": "processed"}

        # ── Envíos y Métodos de Pago
        if interactive_id in ["flow_envios", "auto_flow_credito"]:
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_faq_answer(payload.phone, "faq_envios", internal_api_key, phone_number_id=dest_phone_number_id)
            await save_message(db, conv.id, "outbound", "assistant", "Información de envíos y pagos enviada")
            return {"status": "processed"}
            return {"status": "processed"}

        # ── Flujo: Catálogo In-App (Modo Tienda: ?mode=catalog)
        if interactive_id in ["flow_catalogo", "auto_view_vitrina"]:
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_catalog_in_app(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id, mode="catalog")
            await save_message(db, conv.id, "outbound", "assistant", "Catálogo Webview Modo Tienda enviado")
            return {"status": "processed"}

        # ── Flujo: Asistente Bot In-App (Modo Bot Exclusivo: ?mode=bot)
        if interactive_id in ["flow_asistente", "flow_bot", "auto_asistente"]:
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_catalog_in_app(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id, mode="bot")
            await save_message(db, conv.id, "outbound", "assistant", "Asistente Castor Webview Modo Bot enviado")
            return {"status": "processed"}

        # ── Flujo: Seguimiento de Pedido / Entregas (?mode=tracking, fuera de tienda)
        if interactive_id in ["flow_seguimiento", "flow_pedido"]:
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_catalog_in_app(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id, mode="tracking")
            await save_message(db, conv.id, "outbound", "assistant", "Seguimiento de pedido enviado")
            return {"status": "processed"}

        # ── Flujo: Compras / Ventas y Cartera (?mode=ledger, fuera de tienda, por rol)
        if interactive_id in ["flow_cartera", "flow_compras", "flow_ventas"]:
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_catalog_in_app(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id, mode="ledger")
            await save_message(db, conv.id, "outbound", "assistant", "Cartera y movimientos enviado")
            return {"status": "processed"}

        # ── Catálogo: Top 5 Más Vendidos
        if interactive_id == "flow_top5":
            await clear_flow_state(redis_client, payload.phone)
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_top5_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Catálogo: Top 5 Marcas
        if interactive_id == "flow_marcas":
            await clear_flow_state(redis_client, payload.phone)
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_brands_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Catálogo: Productos por Marca
        if interactive_id.startswith("brand_"):
            await clear_flow_state(redis_client, payload.phone)
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_brand_products(payload.phone, interactive_id, page=1, internal_key=internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Catálogo: Prompt de Búsqueda
        if interactive_id == "flow_search_prompt":
            await set_flow_state(redis_client, payload.phone, {"flow": "product_search", "step": "waiting_query"})
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_search_prompt(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Catálogo: Búsqueda Paginada (ej. search_p_tornillos_2)
        if interactive_id.startswith("search_p_"):
            parts = interactive_id.split("_")
            page = 1
            query = "tornillo"
            if len(parts) >= 4:
                try:
                    page = int(parts[-1])
                    query = "_".join(parts[2:-1]).replace("_", " ")
                except Exception:
                    pass
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_search_results(payload.phone, query, page, internal_key=internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Catálogo: Categorías
        if interactive_id.startswith("cat_"):
            await clear_flow_state(redis_client, payload.phone)
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_products_in_category(payload.phone, interactive_id, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Catálogo: Ver Producto Detalle
        if interactive_id.startswith("prod_view_"):
            await clear_flow_state(redis_client, payload.phone)
            sku = interactive_id.replace("prod_view_", "")
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_product_detail(payload.phone, sku, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Agregar Item
        if interactive_id.startswith("cart_add_"):
            parts = interactive_id.split("_")
            sku = parts[2]
            qty = int(parts[3]) if len(parts) > 3 else 1
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.handle_add_to_cart(payload.phone, sku, qty, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Ver Carrito
        if interactive_id == "cart_view":
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_cart_view(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Menú Modificar Artículos
        if interactive_id == "cart_manage_items":
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_cart_management_menu(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Editar Artículo Específico
        if interactive_id.startswith("cart_edit_"):
            sku = interactive_id.replace("cart_edit_", "")
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_cart_item_editor(payload.phone, sku, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Incrementar Cantidad (+1)
        if interactive_id.startswith("cart_inc_"):
            sku = interactive_id.replace("cart_inc_", "")
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.update_item_quantity(redis_client, payload.phone, sku, +1)
            await in_chat_cart.send_cart_view(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Decrementar Cantidad (-1)
        if interactive_id.startswith("cart_dec_"):
            sku = interactive_id.replace("cart_dec_", "")
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.update_item_quantity(redis_client, payload.phone, sku, -1)
            await in_chat_cart.send_cart_view(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Eliminar Artículo Específico
        if interactive_id.startswith("cart_del_"):
            sku = interactive_id.replace("cart_del_", "")
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.remove_item_from_cart(redis_client, payload.phone, sku)
            await in_chat_cart.send_cart_view(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Carrito: Vaciar Carrito Completo
        if interactive_id == "cart_clear":
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.clear_cart(redis_client, payload.phone)
            await in_chat_cart.send_cart_view(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Checkout: Iniciar Pedido
        if interactive_id == "checkout_start":
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.prompt_delivery_method(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Checkout: Retiro en Sucursal
        if interactive_id == "order_pickup":
            from app.services import in_chat_cart_service as in_chat_cart
            cart = await in_chat_cart.get_cart(redis_client, payload.phone)
            cart["delivery_type"] = "pickup"
            await in_chat_cart.save_cart(redis_client, payload.phone, cart)
            await in_chat_cart.prompt_sucursal_selection(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Checkout: Selección de Sucursal
        if interactive_id.startswith("order_suc_"):
            from app.services import in_chat_cart_service as in_chat_cart
            suc_map = {
                "order_suc_centro": "Centro",
                "order_suc_norte": "Norte",
                "order_suc_sur": "Sur",
                "order_suc_cumbaya": "Cumbayá"
            }
            cart = await in_chat_cart.get_cart(redis_client, payload.phone)
            cart["sucursal"] = suc_map.get(interactive_id, "Centro")
            await in_chat_cart.save_cart(redis_client, payload.phone, cart)
            await in_chat_cart.prompt_payment_method(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Checkout: Envío a Domicilio
        if interactive_id == "order_delivery":
            from app.services import in_chat_cart_service as in_chat_cart
            cart = await in_chat_cart.get_cart(redis_client, payload.phone)
            cart["delivery_type"] = "delivery"
            await in_chat_cart.save_cart(redis_client, payload.phone, cart)
            await set_flow_state(redis_client, payload.phone, {"flow": "cart_delivery", "step": "waiting_address"})
            await flows._send(
                payload.phone,
                "📍 Por favor escribe tu dirección exacta de entrega en este chat (ej. *Av. 10 de Agosto y Colón, Edif. 4*):",
                internal_api_key,
                phone_number_id=dest_phone_number_id
            )
            return {"status": "processed"}

        # ── Checkout: Método de Pago y Finalizar
        if interactive_id.startswith("pay_"):
            method = interactive_id.replace("pay_", "")
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.complete_in_chat_order(
                payload.phone, redis_client, db, method, internal_api_key, phone_number_id=dest_phone_number_id
            )
            return {"status": "processed"}

        # ── Respuesta de Meta WhatsApp Flow (Pantalla nativa completada)
        if interactive_id == "flow_response":
            await clear_flow_state(redis_client, payload.phone)
            flow_data = payload.metadata.get("flow_response_data", {})
            from app.services import in_chat_cart_service as in_chat_cart
            cart = await in_chat_cart.get_cart(redis_client, payload.phone)
            cart["customer_name"] = flow_data.get("nombre") or "Cliente WhatsApp"
            suc = flow_data.get("sucursal") or "Centro"
            cart["delivery_type"] = "delivery" if str(suc).lower() == "domicilio" else "pickup"
            cart["sucursal"] = "Centro" if str(suc).lower() == "domicilio" else suc
            cart["address"] = flow_data.get("direccion")
            await in_chat_cart.save_cart(redis_client, payload.phone, cart)
            
            # Cargar productos del flow al carrito (soporta selección múltiple o 1-tap)
            prods = flow_data.get("productos") or flow_data.get("producto") or []
            if isinstance(prods, str):
                prods = [prods]
            has_valid_prod = False
            for p_sku in prods:
                if p_sku and p_sku != "OTRO_MATERIAL":
                    added = await in_chat_cart.add_item_to_cart(redis_client, payload.phone, p_sku, 1)
                    if added:
                        has_valid_prod = True
                
            payment_method = flow_data.get("metodo_pago", "efectivo")
            if has_valid_prod:
                await in_chat_cart.complete_in_chat_order(
                    payload.phone, redis_client, db, payment_method, internal_api_key, phone_number_id=dest_phone_number_id
                )
            else:
                msg_text = (
                    f"¡Muchas gracias {cart['customer_name']}! 🦫\n\n"
                    f"📋 *Solicitud de Cotización Especial Recibida*\n"
                    f"• *Modalidad:* {suc}\n"
                    f"• *Forma de pago:* {payment_method.capitalize()}\n\n"
                    "Un asesor comercial revisará tu lista y te responderá con precios de distribuidor en unos minutos."
                )
                await flows._send(payload.phone, msg_text, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Flujo: Estado de pedido
        if interactive_id == "flow_pedido":
            await set_flow_state(redis_client, payload.phone, {"flow": "order_status", "step": "waiting_id"})
            await flows.send_order_status_request(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Flujo: Mis tickets
        if interactive_id == "flow_ticket":
            await set_flow_state(redis_client, payload.phone, {"flow": "ticket_status", "step": "waiting_id"})
            await flows.send_ticket_request(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Flujo: FAQ menú interactivo
        if interactive_id == "flow_faq":
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_faq_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── FAQ específica
        if interactive_id.startswith("faq_"):
            await clear_flow_state(redis_client, payload.phone)
            await flows.send_faq_answer(payload.phone, interactive_id, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Flujo: Asesor (pedir confirmación)
        if interactive_id == "flow_asesor":
            await flows.send_advisor_confirmation(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # ── Confirmar transferencia a asesor por sucursal
        if interactive_id.startswith("confirm_asesor_"):
            suc_key = interactive_id.replace("confirm_asesor_", "")
            suc_map = {
                "norte": "Norte",
                "centro": "Centro",
                "sur": "Sur",
                "cumbaya": "Cumbayá"
            }
            suc_name = suc_map.get(suc_key, suc_key.capitalize())
            await _do_handoff(payload.phone, conv, db, redis_client, ai_service, session_id, sucursal=suc_name, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

    # ── 3. Text Flow State Machine ─────────────────────────────
    flow_state = await get_flow_state(redis_client, payload.phone)
    await save_message(db, conv.id, "inbound", "user", sanitized, payload.message_id)

    if flow_state:
        flow = flow_state.get("flow")
        step = flow_state.get("step")

        # Waiting for product search query
        if flow == "product_search" and step == "waiting_query":
            await clear_flow_state(redis_client, payload.phone)
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_search_results(payload.phone, sanitized, page=1, internal_key=internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # Waiting for order ID
        if flow == "order_status" and step == "waiting_id":
            await clear_flow_state(redis_client, payload.phone)
            await flows.handle_order_result(
                payload.phone, sanitized, internal_api_key, redis_client, phone_number_id=dest_phone_number_id
            )
            return {"status": "processed"}

        # Waiting for delivery address
        if flow == "cart_delivery" and step == "waiting_address":
            from app.services import in_chat_cart_service as in_chat_cart
            cart = await in_chat_cart.get_cart(redis_client, payload.phone)
            cart["address"] = sanitized
            await in_chat_cart.save_cart(redis_client, payload.phone, cart)
            await clear_flow_state(redis_client, payload.phone)
            await in_chat_cart.prompt_payment_method(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            return {"status": "processed"}

        # Waiting for ticket ID
        if flow == "ticket_status" and step == "waiting_id":
            await clear_flow_state(redis_client, payload.phone)
            await flows.handle_ticket_result(
                payload.phone, sanitized, internal_api_key, redis_client, phone_number_id=dest_phone_number_id
            )
            return {"status": "processed"}

    # ── 4. Intent & Keyword Routing ───────────────────────────
    clean_msg = sanitized.lower().strip()

    # Mensajes multimedia entrantes (Fotos, Videos, Audios, Documentos)
    if payload.metadata.get("media_type"):
        mtype = payload.metadata.get("media_type")
        m_msg = "¡Muchas gracias! 📁 Hemos recibido tu archivo adjunto. Un asesor comercial humano lo revisará en Chatwoot para atenderte."
        if mtype == "audio":
            m_msg = "¡Muchas gracias! 🎙️ Hemos recibido tu nota de voz. Nuestro equipo comercial la escuchará de inmediato en Chatwoot para atenderte."
        elif mtype == "image":
            m_msg = "¡Muchas gracias! 📷 Hemos recibido tu imagen. Nuestro equipo comercial la revisará de inmediato en Chatwoot para asesorarte."
        elif mtype == "video":
            m_msg = "¡Muchas gracias! 🎥 Hemos recibido tu video. Nuestro equipo comercial lo revisará de inmediato en Chatwoot para atenderte."

        buttons = [
            {"id": "flow_catalogo", "title": "🛍️ Ver Catálogo"},
            {"id": "flow_pedido", "title": "📦 Consultar Pedido"},
            {"id": "flow_asesor", "title": "👨‍💼 Hablar con Asesor"}
        ]
        await flows._send_buttons(payload.phone, m_msg, buttons, header="🛠️ Ferretería Castor", internal_key=internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", m_msg)
        return {"status": "processed"}

    # Saludos y Menú Principal
    greeting_words = ["hola", "hi", "hello", "buenas", "buenos", "hey", "buen dia", "buenos dias", "inicio", "start", "menu", "menú", "0", "volver al menu"]
    if any(clean_msg.startswith(g) or clean_msg == g for g in greeting_words):
        clean_p = payload.phone.replace("+", "").replace(" ", "").strip()
        # Control anti-ráfaga: evitar que mensajes acumulados o múltiples 'hola' seguidos disparen doble respuesta
        can_send_welcome = await redis_client.set(f"cooldown_welcome:{clean_p}", "1", ex=3, nx=True)
        if not can_send_welcome:
            logger.info(f"Saludo repetido/acumulado amortiguado para {clean_p} (anti-ráfaga activo)")
            return {"status": "ignored_welcome_debounce"}

        await clear_flow_state(redis_client, payload.phone)
        await flows.send_welcome_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", "Menú de bienvenida enviado")
        return {"status": "processed"}

    # Búsqueda inteligente directa de productos (Tornillos, marcas, herramientas, materiales)
    search_keywords = [
        "tornillo", "tornillos", "perno", "pernos", "tuerca", "arandela", "remache", "fijacion", "fijaciones",
        "taladro", "rotomartillo", "amoladora", "sierra", "disco", "broca", "brocas",
        "llave", "llaves", "martillo", "flexometro", "destornillador",
        "cemento", "varilla", "varillas", "pala", "carretilla", "adelca", "selvalegre", "holcim",
        "pintura", "pinturas", "latex", "vinilac", "esmalte", "rodillo", "brocha",
        "tubo", "tubos", "pvc", "griferia", "bomba", "bombas", "plastigama",
        "cable", "cables", "foco", "focos", "led", "tomacorriente", "bticino",
        "dewalt", "makita", "stanley", "truper", "bosch"
    ]
    is_search_intent = (
        clean_msg.startswith("buscar ") or
        clean_msg.startswith("precio de ") or
        clean_msg.startswith("tienen ") or
        clean_msg.startswith("venden ") or
        any(k in clean_msg.split() or clean_msg == k for k in search_keywords)
    )
    if is_search_intent:
        clean_p = payload.phone.replace("+", "").replace(" ", "").strip()
        can_search = await redis_client.set(f"cooldown_search:{clean_p}", "1", ex=2, nx=True)
        if can_search:
            query_term = (
                clean_msg.replace("buscar", "")
                .replace("precio de", "")
                .replace("tienen", "")
                .replace("venden", "")
                .strip() or clean_msg
            )
            await clear_flow_state(redis_client, payload.phone)
            from app.services import in_chat_cart_service as in_chat_cart
            await in_chat_cart.send_search_results(payload.phone, query_term, page=1, internal_key=internal_api_key, phone_number_id=dest_phone_number_id)
            await save_message(db, conv.id, "outbound", "assistant", f"Búsqueda interactiva enviada: {query_term}")
            return {"status": "processed"}

    # 1. Catálogo interactivo In-App Webview (Opción 1 del menú o keywords)
    if clean_msg in ["1", "1.", "catalogo", "catálogo", "productos", "inventario", "precios", "tienda", "comprar", "lista de productos"]:
        await clear_flow_state(redis_client, payload.phone)
        await flows.send_catalog_link(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", "Catálogo interactivo enviado")
        return {"status": "processed"}

    # 2. Ir directo al Asesor (Opción 2 del Menú Principal o palabras clave)
    direct_advisor_keywords = [
        "2", "2.", "asesor", "asesora", "hablar con asesor", "hablar con un asesor",
        "comunicarme con un asesor", "ir directo al asesor", "directo al asesor",
        "humano", "asesor humano", "agente", "atencion al cliente", "atención al cliente",
        "persona", "vendedor", "ayuda humano", "admin", "administracion", "administración",
        "facturacion", "facturación", "factura", "proveedor", "proveedores", "cobranza", "cobranzas",
        "gerencia", "contabilidad"
    ]
    if any(clean_msg == k or clean_msg.startswith(k) for k in direct_advisor_keywords) or clean_msg in ["6", "6."]:
        clean_p = payload.phone.replace("+", "").replace(" ", "").strip()
        can_send_advisor = await redis_client.set(f"cooldown_advisor:{clean_p}", "1", ex=3, nx=True)
        if not can_send_advisor:
            logger.info(f"Petición de asesor duplicada en ráfaga para {clean_p} (amortiguada)")
            return {"status": "ignored_advisor_debounce"}

        await clear_flow_state(redis_client, payload.phone)

        # Pausar el bot para permitir intervención humana
        conv.status = "human_active"
        db.add(conv)
        await db.commit()

        # Condicionar respuesta según si es consulta administrativa o línea de Grupo Bonilla
        is_admin_req = (
            any(k in clean_msg for k in ["admin", "administra", "factur", "proveed", "cobran", "gerenc", "contab"]) or
            payload.phone.replace("+", "") in ["593992451085"] or
            payload.metadata.get("instance") == "bonilla_1085"
        )
        admin_link = "https://wa.me/593992451085?text=Hola,%20solicito%20atenci%C3%B3n%20administrativa"

        if is_admin_req:
            reply = (
                "👨‍💼 *Atención Administrativa Directa — Grupo Bonilla*\n\n"
                "Hemos canalizado tu consulta con el equipo administrativo.\n\n"
                "🏢 *Línea Administrativa:* +593 99 245 1085\n"
                f"👉 Toca aquí para escribir directo: {admin_link}\n\n"
                "Un asesor tomará esta conversación en breve. ¡Gracias por tu paciencia!"
            )
        else:
            reply = (
                "👨‍💼 *Atención con Asesor Humano*\n\n"
                "¡Con gusto! Te hemos transferido con nuestro equipo para atenderte personalmente.\n\n"
                "🏢 *¿Consultas Administrativas, Facturación o Proveedores?*\n"
                f"• Escribe directo a la línea de administración: {admin_link}\n\n"
                "🦫 *Ventas y Cotizaciones Ferretería Castor:*\n"
                "• El bot ha sido pausado. Un asesor comercial te responderá directamente por este chat."
            )

        await _gateway_send_text(payload.phone, reply, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", reply)

        # Notificar a Chatwoot con alta prioridad y nota interna
        if chatwoot.is_configured:
            try:
                target_ib = 151924 if is_admin_req else (payload.metadata.get("inbox_id") or 150556)
                cw_cid = await chatwoot.get_or_create_contact(payload.phone, f"Cliente +{payload.phone}", inbox_id=target_ib)
                if cw_cid:
                    cw_cvid = await chatwoot.get_or_create_conversation(cw_cid, inbox_id=target_ib)
                    if cw_cvid:
                        await chatwoot.update_conversation_status(cw_cvid, "open")
                        labels = ["asesor-humano", "prioridad-alta"]
                        if is_admin_req:
                            labels.append("atencion-administrativa")
                        await chatwoot.add_conversation_labels(cw_cvid, labels)
                        await chatwoot.set_conversation_custom_attributes(cw_cvid, {
                            "flujo_actual": "Asesor Humano Solicitado",
                            "solicitud_admin": "Sí" if is_admin_req else "No",
                            "tiempo_respuesta_frt": "Esperando respuesta..."
                        })
                        note = (
                            f"🚨 *CLIENTE SOLICITA ASESOR HUMANO (Opción Directa)*\n\n"
                            f"• *Cliente:* +{payload.phone}\n"
                            f"• *Área:* {'Administración / Facturación' if is_admin_req else 'Ventas Comercial'}\n"
                            f"• *Mensaje del cliente:* \"{sanitized}\"\n"
                            f"• *Estado del bot:* Pausado automáticamente para permitir la intervención humana."
                        )
                        await chatwoot.post_message(cw_cvid, note, is_private=True)
            except Exception as cw_e:
                logger.error(f"Error alertando a Chatwoot en handoff directo: {cw_e}")

        return {"status": "processed"}

    # Consultar Pedido (keywords de pedido o código directo SO- / CAST- / OP-)
    order_inquiry_keywords = ["pedido", "pedidos", "consultar pedido", "mi pedido", "estado de pedido", "rastreo", "orden", "rastrear"]
    if any(clean_msg == k or clean_msg.startswith(k) for k in order_inquiry_keywords) or clean_msg.startswith("so-") or clean_msg.startswith("#so-") or clean_msg.startswith("cast-") or clean_msg.startswith("op-") or clean_msg.startswith("#cast-") or clean_msg.startswith("#op-"):
        await clear_flow_state(redis_client, payload.phone)
        if clean_msg.startswith("so-") or clean_msg.startswith("#so-") or clean_msg.startswith("cast-") or clean_msg.startswith("op-") or clean_msg.startswith("#cast-") or clean_msg.startswith("#op-"):
            await flows.handle_order_result(payload.phone, sanitized, internal_api_key, redis_client, phone_number_id=dest_phone_number_id)
            await save_message(db, conv.id, "outbound", "assistant", f"Consulta de pedido {sanitized}")
        else:
            await set_flow_state(redis_client, payload.phone, {"flow": "order_status", "step": "waiting_id"})
            await flows.send_order_status_request(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
            await save_message(db, conv.id, "outbound", "assistant", "Solicitud de ID de pedido enviada")
        return {"status": "processed"}

    # 3. Categorías de Productos Ferretería (Opción 3 del menú)
    if clean_msg in ["3", "3.", "categoria", "categorias", "categorías", "herramientas"]:
        await clear_flow_state(redis_client, payload.phone)
        from app.services import in_chat_cart_service as in_chat_cart
        await in_chat_cart.send_categories_menu(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", "Categorías de productos enviadas")
        return {"status": "processed"}

    # 4. Horarios y Sucursales (Opción 4 del menú)
    horarios_keywords = ["4", "4.", "horario", "horarios", "a que hora", "a qué hora", "hora", "abren", "cierran", "atencion", "atención", "donde estan", "dónde están", "ubicacion", "ubicación", "sucursal", "sucursales", "direccion", "dirección", "donde queda", "dónde queda"]
    if any(k in clean_msg for k in horarios_keywords) or clean_msg in ["4", "4.", "horarios"]:
        await clear_flow_state(redis_client, payload.phone)
        await flows.send_faq_answer(payload.phone, "faq_horarios", internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", "Información de horarios y sucursales enviada")
        return {"status": "processed"}

    # 5. Envíos y Métodos de Pago (Opción 5 del menú)
    envios_keywords = ["5", "5.", "envio", "envíos", "entregas", "flete", "cobertura", "pago", "pagos", "metodos de pago", "transferencia"]
    if any(k in clean_msg for k in envios_keywords):
        await clear_flow_state(redis_client, payload.phone)
        await flows.send_faq_answer(payload.phone, "faq_envios", internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", "Información de envíos y pagos enviada")
        return {"status": "processed"}

    # 6. Hablar con Asesor Humano / Transferencia (Opción 6 del menú)
    advisor_keywords = ["6", "6.", "asesor", "asesora", "hablar con asesor", "hablar con un asesor", "comunicarme con un asesor", "humano", "agente", "atencion al cliente", "atención al cliente", "persona", "vendedor", "ayuda humano"]
    if any(k in clean_msg for k in advisor_keywords) or clean_msg in ["6", "6.", "asesor"]:
        await flows.send_advisor_confirmation(payload.phone, internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", "Opciones de asesor por sucursal enviadas")
        return {"status": "processed"}

    # Ver Carrito directo
    if "carrito" in clean_msg or "mi carrito" in clean_msg:
        await clear_flow_state(redis_client, payload.phone)
        from app.services import in_chat_cart_service as in_chat_cart
        await in_chat_cart.send_cart_view(payload.phone, redis_client, internal_api_key, phone_number_id=dest_phone_number_id)
        await save_message(db, conv.id, "outbound", "assistant", "Vista de carrito enviada")
        return {"status": "processed"}

    # ── 5. Free-text → LangChain Ferretería Castor AI ───────────────────────
    ai_response = await ai_service.get_prediction(sanitized, session_id, phone=payload.phone)
    await save_message(db, conv.id, "outbound", "assistant", ai_response)

    # Enviar respuesta IA con botones de navegación
    await flows.send_ai_response_with_menu(payload.phone, ai_response, internal_api_key, phone_number_id=dest_phone_number_id)
    return {"status": "processed", "session_id": session_id}
    return {"status": "processed", "session_id": session_id}


async def _do_handoff(phone: str, conv, db, redis_client, ai_service: Optional[LangChainService] = None, session_id: str = "", sucursal: Optional[str] = None, phone_number_id: Optional[str] = None):
    """Ejecuta la transferencia a asesor humano."""
    try:
        reason = f"Solicitud del usuario (Sucursal: {sucursal})" if sucursal else "Solicitud del usuario"
        summary = f"El cliente solicitó hablar con un asesor de la sucursal {sucursal or 'no especificada'} desde el menú interactivo."
        async with httpx.AsyncClient() as client:
            resp = await client.post(
                f"http://backend:8080/tools/handoff?session_id={session_id}",
                json={"session_id": session_id, "phone": phone, "reason": reason, "summary": summary, "sucursal": sucursal, "phone_number_id": phone_number_id},
                timeout=10.0
            )
        if resp.status_code == 200:
            try:
                await redis_client.incr("metrics:handoffs")
            except Exception:
                pass
            return  # HandoffService already sent the appropriate welcome/queue message to the client
            
        msg = "⚠️ No pudimos conectarte en este momento. Por favor intenta más tarde o llámanos directamente."
        
        target_access_token = None
        mapping = settings.whatsapp_inbox_mapping or {}
        if phone_number_id and phone_number_id in mapping:
            target_access_token = mapping[phone_number_id].get("access_token")
        await _gateway_send_text(phone, msg, phone_number_id=phone_number_id, access_token=target_access_token)
        db_msg = DBMessage(conversation_id=conv.id, direction="outbound", role="assistant", content=msg, message_type="text")
        db.add(db_msg)
        await db.commit()
    except Exception as e:
        logger.error(f"Handoff error: {e}")
        target_access_token = None
        mapping = settings.whatsapp_inbox_mapping or {}
        if phone_number_id and phone_number_id in mapping:
            target_access_token = mapping[phone_number_id].get("access_token")
        await _gateway_send_text(phone, "⚠️ Error al conectar con el asesor. Intenta nuevamente.", phone_number_id=phone_number_id, access_token=target_access_token)


@router.post("/webhooks/chatwoot")
async def chatwoot_webhook(
    payload: Dict[str, Any] = Body(...),
    db: AsyncSession = Depends(get_db_session),
    redis_client = Depends(get_redis)
):
    """Webhook para recibir respuestas desde Chatwoot y reenviarlas a WhatsApp."""
    logger.info(f"Chatwoot Webhook Payload received: {payload}")
    event = payload.get("event")
    message_type = payload.get("message_type")
    is_private = payload.get("private", False)

    if event == "message_created" and message_type == "outgoing" and not is_private:
        msg_id = payload.get("id")
        if msg_id:
            lock_key = f"cw_msg_id:{msg_id}"
            is_new = await redis_client.set(lock_key, "1", ex=300, nx=True)
            if not is_new:
                logger.info(f"Ignorando duplicado de webhook Chatwoot para mensaje {msg_id}")
                return {"status": "duplicate"}
            await redis_client.set(f"cw_out_sent:{msg_id}", "1", ex=120)

        # Evitar bucles: Solo reenviar si el mensaje fue escrito por un agente humano
        sender = payload.get("sender")
        if not isinstance(sender, dict) or sender.get("type") != "user":
            logger.info("Ignorando mensaje saliente automático/bot para evitar bucle recursivo.")
            return {"status": "ignored_loop_prevention"}

        content = payload.get("content")
        conversation = payload.get("conversation", {})
        inbox_id = conversation.get("inbox_id")
        
        # Reverse lookup phone_number_id and access_token based on Chatwoot inbox_id
        target_phone_number_id = None
        target_access_token = None
        mapping = settings.whatsapp_inbox_mapping or {}
        for pid, mapping_info in mapping.items():
            if mapping_info.get("inbox_id") == inbox_id:
                target_phone_number_id = pid
                target_access_token = mapping_info.get("access_token")
                break

        # Obtener el número de teléfono del cliente de forma robusta
        phone = conversation.get("meta", {}).get("sender", {}).get("phone_number")
        if not phone:
            contact_inbox = conversation.get("contact_inbox", {})
            if isinstance(contact_inbox, dict):
                contact = contact_inbox.get("contact", {})
                if isinstance(contact, dict):
                    phone = contact.get("phone_number")
        if not phone:
            meta = payload.get("meta", {})
            sender = meta.get("sender", {}) if isinstance(meta, dict) else {}
            phone = sender.get("phone_number") if isinstance(sender, dict) else None

        if phone:
            clean_phone = phone.replace("+", "").strip()
            norm_content = (content or "").strip()
            import hashlib
            cw_sig = hashlib.md5(f"{clean_phone}:{norm_content}".encode()).hexdigest()

            # Evitar rebotes: Si este mensaje fue escrito en WhatsApp (móvil/web), NO volver a enviarlo a WhatsApp
            if await redis_client.get(f"wa_to_cw:{cw_sig}") or (msg_id and await redis_client.get(f"wa_to_cw:{msg_id}")):
                logger.info(f"Ignorando reenvío a WhatsApp: mensaje originado en WhatsApp ({msg_id})")
                return {"status": "ignored_origin_whatsapp"}

            # Registrar que este mensaje va de Chatwoot a WhatsApp para que Evolution no lo duplique
            await redis_client.set(f"cw_to_evo:{cw_sig}", "1", ex=60)
            if msg_id:
                await redis_client.set(f"cw_to_evo:{msg_id}", "1", ex=60)

            # ── Medir tiempo de respuesta (FRT) del asesor y métricas de salida ──
            try:
                wait_ts = await redis_client.get(f"cust_wait_ts:{clean_phone}")
                frt_delta = None
                if wait_ts:
                    import time
                    frt_delta = int(time.time()) - int(wait_ts)
                    if 0 <= frt_delta < 86400:
                        await redis_client.lpush("metrics:frt_samples", str(frt_delta))
                        await redis_client.ltrim("metrics:frt_samples", 0, 100)
                    await redis_client.delete(f"cust_wait_ts:{clean_phone}")
                await redis_client.incr("metrics:outbound_messages")

                # Actualizar métrica de FRT y etiqueta en Chatwoot
                cw_conv_id = conversation.get("id")
                if cw_conv_id and frt_delta is not None:
                    frt_display = f"{frt_delta}s" if frt_delta < 60 else f"{frt_delta // 60}m {frt_delta % 60}s"
                    chatwoot_service = ChatwootService()
                    await chatwoot_service.set_conversation_custom_attributes(cw_conv_id, {
                        "tiempo_respuesta_frt": frt_display,
                        "flujo_actual": "Atendido por Asesor Humano"
                    })
                    label = "frt-rapido" if frt_delta <= 60 else "frt-normal"
                    await chatwoot_service.add_conversation_labels(cw_conv_id, [label, "atendido-asesor"])
            except Exception as frt_err:
                logger.debug(f"Error registrando FRT en chatwoot_webhook: {frt_err}")

            # Cuando un asesor humano responde en Chatwoot, pasamos el estado a human_active para que el bot pause sus respuestas automáticas
            try:
                from app.services.session_service import SessionService
                session_id = SessionService.derive_session_id(clean_phone, target_phone_number_id)
                from app.repositories.conversation_repository import ConversationRepository
                repo = ConversationRepository(db)
                conv = await repo.get_by_session_id(session_id)
                if conv:
                    conv.status = "human_active"
                    db.add(conv)
                    await db.commit()
            except Exception as check_err:
                logger.error(f"Error actualizando estado a human_active: {check_err}")

            # ── Comandos de Control Rápido del Bot (/bot off, /bot on, /pausar, /activar) ──
            content_lower = str(content or "").strip().lower()
            cw_conv_id = conversation.get("id")
            
            if content_lower in ["/bot off", "/bot pausar", "/bot pausa", "/pausar", "/silencio"]:
                try:
                    if conv:
                        conv.status = "human_active"
                        db.add(conv)
                        await db.commit()
                    cw_srv = ChatwootService()
                    await cw_srv.post_message(cw_conv_id, "⏸️ *BOT DESACTIVADO:* El bot ha sido pausado para este cliente. El asesor humano tiene el control exclusivo de la conversación.", is_private=True)
                    await cw_srv.add_conversation_labels(cw_conv_id, ["bot-pausado", "asesor-humano"])
                except Exception as e:
                    logger.error(f"Error pausando bot via comando: {e}")
                return {"status": "bot_paused_by_command"}

            elif content_lower in ["/bot on", "/bot activar", "/activar", "/bot reanudar"]:
                try:
                    if conv:
                        conv.status = "bot_active"
                        db.add(conv)
                        await db.commit()
                        from app.repositories.audit_repository import AuditRepository
                        audit_repo = AuditRepository(db)
                        active_handoff = await audit_repo.get_active_handoff(conv.id)
                        if active_handoff:
                            await audit_repo.resolve_handoff(active_handoff.id, "Chatwoot Agent Command")
                        await redis_client.delete(f"flow_state:{clean_phone}")
                        
                    cw_srv = ChatwootService()
                    await cw_srv.post_message(cw_conv_id, "▶️ *BOT REACTIVADO:* El bot vuelve a estar activo y responderá automáticamente las próximas consultas del cliente.", is_private=True)
                    await cw_srv.add_conversation_labels(cw_conv_id, ["bot-activo"])
                except Exception as e:
                    logger.error(f"Error reactivando bot via comando: {e}")
                return {"status": "bot_activated_by_command"}

            # Determinar instancia de WhatsApp según la bandeja de Chatwoot
            outbound_instance = "bonilla_1085" if (inbox_id == 151924 or str(inbox_id) == "151924") else "sucursal_centro"

            # 1. Reenvío de adjuntos multimedia (fotos, videos, audios, documentos)
            attachments = payload.get("attachments", [])
            has_sent_media = False
            if attachments:
                for att in attachments:
                    file_url = att.get("data_url") or att.get("file_url")
                    file_type = att.get("file_type", "image")
                    if file_url:
                        logger.info(f"Reenvío de adjunto Chatwoot ({file_type}) a WhatsApp ({clean_phone}, inst: {outbound_instance}): {file_url}")
                        await _gateway_send_media(
                            clean_phone,
                            media_type=file_type,
                            media_url=file_url,
                            caption=content or "",
                            phone_number_id=target_phone_number_id,
                            access_token=target_access_token,
                            instance=outbound_instance
                        )
                        has_sent_media = True

            # 2. Reenvío de texto si no fue enviado como caption de adjunto
            if content and not has_sent_media:
                logger.info(f"Reenvío de Chatwoot a WhatsApp ({clean_phone}, inbox: {inbox_id}, inst: {outbound_instance}): {content[:50]}...")
                try:
                    await _gateway_send_text(
                        clean_phone,
                        content,
                        phone_number_id=target_phone_number_id,
                        access_token=target_access_token,
                        sync_to_chatwoot=False,
                        instance=outbound_instance
                    )

                    # Registrar mensaje localmente
                    from app.db.tables import Message as DBMessage
                    if conv:
                        db_msg = DBMessage(
                            conversation_id=conv.id,
                            direction="outbound",
                            role="seller",
                            content=content,
                            message_type="text"
                        )
                        db.add(db_msg)
                        await db.commit()
                except Exception as e:
                    logger.error(f"Error reenviando mensaje de Chatwoot a WhatsApp: {e}")

    elif event == "conversation_status_changed":
        conversation = payload.get("conversation")
        if not isinstance(conversation, dict):
            conversation = payload
            
        status = conversation.get("status")

        if status == "resolved":
            inbox_id = conversation.get("inbox_id")
            
            # Reverse lookup phone_number_id and access_token based on Chatwoot inbox_id
            target_phone_number_id = None
            target_access_token = None
            mapping = settings.whatsapp_inbox_mapping or {}
            for pid, mapping_info in mapping.items():
                if mapping_info.get("inbox_id") == inbox_id:
                    target_phone_number_id = pid
                    target_access_token = mapping_info.get("access_token")
                    break

            contact = conversation.get("contact")
            phone = contact.get("phone_number") if isinstance(contact, dict) else None
            if not phone:
                meta = conversation.get("meta", {})
                if isinstance(meta, dict):
                    sender = meta.get("sender", {})
                    if isinstance(sender, dict):
                        phone = sender.get("phone_number")

            if phone:
                clean_phone = phone.replace("+", "").strip()
                logger.info(f"Conversación de Chatwoot resuelta para el cliente ({clean_phone}). Reactivando el bot...")

                try:
                    from app.services.session_service import SessionService
                    from app.repositories.conversation_repository import ConversationRepository
                    from app.db.tables import Conversation, Message as DBMessage
                    from sqlalchemy import select

                    conv_repo = ConversationRepository(db)
                    session_service = SessionService(db, redis_client)
                    phone_hash = session_service.derive_phone_hash(clean_phone)

                    stmt = select(Conversation).where(Conversation.phone_hash == phone_hash).order_by(Conversation.last_activity_at.desc())
                    res = await db.execute(stmt)
                    conv = res.scalars().first()

                    if conv:
                        conv.status = "bot_active"
                        db.add(conv)

                        # Resolve active handoffs in local database
                        from app.repositories.audit_repository import AuditRepository
                        audit_repo = AuditRepository(db)
                        active_handoff = await audit_repo.get_active_handoff(conv.id)
                        if active_handoff:
                            await audit_repo.resolve_handoff(active_handoff.id, "Chatwoot Agent")

                        await redis_client.delete(f"flow_state:{clean_phone}")

                        msg = "✅ *Atención personalizada finalizada.* Nuestro asistente virtual de Ferretería Castor 🦫 vuelve a estar disponible para ti. Escribe *hola* o *menu* si requieres cotizaciones, catálogo o disponibilidad de productos."
                        await _gateway_send_text(clean_phone, msg, phone_number_id=target_phone_number_id, access_token=target_access_token)

                        db_msg = DBMessage(
                            conversation_id=conv.id,
                            direction="outbound",
                            role="assistant",
                            content=msg,
                            message_type="text"
                        )
                        db.add(db_msg)
                        await db.commit()
                except Exception as e:
                    logger.error(f"Error reactivando el bot tras resolución de Chatwoot: {e}")

    return {"status": "ok"}
