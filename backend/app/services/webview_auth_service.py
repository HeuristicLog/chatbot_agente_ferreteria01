"""
Webview Auth Service — Seguridad Nivel Producción
Implementa:
  1. Cifrado autenticado en reposo (Fernet: AES-128-CBC + HMAC-SHA256) para sesiones en Redis.
  2. Llaves de Redis hasheadas con SHA-256 (el token plano jamás se guarda como key).
  3. Rotación de token de un solo uso (One-Time URL Token Exchange) al abrir el Webview.
  4. Device Binding (vinculación criptográfica al User-Agent del navegador).
  5. Rate Limiting en Redis contra fuerza bruta y scraping.
  6. Revocación inmediata de sesión (logout).
"""
import base64
import hashlib
import hmac
import json
import logging
import os
import secrets
from typing import Optional, Dict, Any

from cryptography.fernet import Fernet, InvalidToken
from sqlalchemy import select
from sqlalchemy.ext.asyncio import AsyncSession

from app.db.tables import BusinessContact

logger = logging.getLogger("chatbot-api.services.webview_auth")

COOKIE_NAME = "castor_wv_session"
REDIS_PREFIX = "wv_session:"
RATE_LIMIT_PREFIX = "wv_rl:"
DEFAULT_TTL_SECONDS = 7200  # 2 horas

ROLE_LABELS = {
    "client": "Cliente",
    "supplier": "Proveedor",
    "seller": "Asesor Comercial"
}


def _get_fernet() -> Fernet:
    """Obtiene instancia Fernet usando WEBVIEW_ENCRYPTION_KEY de .env (o deriva una segura con SHA-256)."""
    raw_key = os.getenv("WEBVIEW_ENCRYPTION_KEY", "").strip()
    if raw_key:
        try:
            return Fernet(raw_key.encode("utf-8"))
        except Exception:
            # Derivar llave Fernet válida de 32 bytes base64 si la cadena no tiene formato Fernet exacto
            digest = hashlib.sha256(raw_key.encode("utf-8")).digest()
            return Fernet(base64.urlsafe_b64encode(digest))

    fallback_secret = os.getenv("INTERNAL_API_KEY", "ferreteria_castor_default_secret_2026")
    digest = hashlib.sha256(fallback_secret.encode("utf-8")).digest()
    return Fernet(base64.urlsafe_b64encode(digest))


def _hash_token(token: str) -> str:
    """Hashea el token con SHA-256 para nunca almacenar el token en claro como llave en Redis."""
    return hashlib.sha256(token.encode("utf-8")).hexdigest()


def _hash_user_agent(user_agent: Optional[str]) -> str:
    """Genera huella SHA-256 del dispositivo/navegador (Device Binding)."""
    ua = (user_agent or "unknown").strip().lower()
    return hashlib.sha256(ua.encode("utf-8")).hexdigest()[:24]


def encrypt_payload(data: Dict[str, Any]) -> str:
    """Cifra un diccionario JSON con Fernet (AES + HMAC-SHA256)."""
    f = _get_fernet()
    raw = json.dumps(data, ensure_ascii=False).encode("utf-8")
    return f.encrypt(raw).decode("utf-8")


def decrypt_payload(ciphertext: str) -> Optional[Dict[str, Any]]:
    """Descifra y verifica firma HMAC de un payload Fernet."""
    try:
        f = _get_fernet()
        raw = f.decrypt(ciphertext.encode("utf-8"))
        return json.loads(raw.decode("utf-8"))
    except (InvalidToken, ValueError, TypeError) as e:
        logger.warning(f"Fallo al descifrar sesión Webview (posible manipulación): {e}")
        return None


def normalize_phone(phone: Optional[str]) -> str:
    if not phone:
        return ""
    return "".join(ch for ch in str(phone) if ch.isdigit())


def mask_phone(phone: str) -> str:
    clean = normalize_phone(phone)
    if len(clean) <= 4:
        return "****"
    return f"{'•' * (len(clean) - 4)}{clean[-4:]}"


async def lookup_contact_profile(db: AsyncSession, phone: str, default_sucursal: str = "Centro") -> Dict[str, Any]:
    """Consulta el perfil y rol (client / supplier / seller) en PostgreSQL."""
    clean_p = normalize_phone(phone)
    if not clean_p:
        return {
            "phone": "",
            "masked_phone": "Invitado",
            "name": "Invitado Castor",
            "role": "client",
            "role_label": "Cliente",
            "company_name": None,
            "sucursal": default_sucursal,
            "credit_limit": 0.0,
            "balance_due": 0.0,
            "authenticated": False
        }

    stmt = select(BusinessContact).where(
        BusinessContact.phone == clean_p,
        BusinessContact.is_active == True
    )
    res = await db.execute(stmt)
    contact = res.scalar_one_or_none()

    if not contact and len(clean_p) >= 9:
        suffix = clean_p[-9:]
        stmt_alt = select(BusinessContact).where(
            BusinessContact.phone.like(f"%{suffix}"),
            BusinessContact.is_active == True
        )
        res_alt = await db.execute(stmt_alt)
        contact = res_alt.scalar_one_or_none()

    if contact:
        role = contact.role or "client"
        return {
            "phone": contact.phone,
            "masked_phone": mask_phone(contact.phone),
            "name": contact.name,
            "role": role,
            "role_label": ROLE_LABELS.get(role, "Cliente"),
            "company_name": contact.company_name,
            "sucursal": contact.sucursal or default_sucursal,
            "credit_limit": float(contact.credit_limit or 0),
            "balance_due": float(contact.balance_due or 0),
            "authenticated": True
        }

    return {
        "phone": clean_p,
        "masked_phone": mask_phone(clean_p),
        "name": "Cliente Castor",
        "role": "client",
        "role_label": "Cliente",
        "company_name": None,
        "sucursal": default_sucursal,
        "credit_limit": 0.0,
        "balance_due": 0.0,
        "authenticated": True
    }


async def create_webview_token(
    redis_client: Any,
    phone: str,
    sucursal: str = "Centro",
    db: Optional[AsyncSession] = None,
    ttl_seconds: int = DEFAULT_TTL_SECONDS,
    user_agent: Optional[str] = None,
    one_time: bool = False
) -> str:
    """Crea un token opaco aleatorio y guarda el payload CIFRADO con Fernet bajo llave SHA-256 en Redis."""
    clean_p = normalize_phone(phone)
    token = f"wv_{secrets.token_urlsafe(24)}"

    profile: Dict[str, Any] = {
        "phone": clean_p,
        "role": "client",
        "name": "Cliente Castor",
        "sucursal": sucursal or "Centro"
    }

    if db is not None and clean_p:
        try:
            profile = await lookup_contact_profile(db, clean_p, default_sucursal=sucursal or "Centro")
        except Exception as e:
            logger.debug(f"No se pudo consultar perfil en BD al emitir token: {e}")

    payload = {
        "phone": profile.get("phone", clean_p),
        "role": profile.get("role", "client"),
        "name": profile.get("name", "Cliente Castor"),
        "sucursal": profile.get("sucursal", sucursal or "Centro"),
        "ua_hash": _hash_user_agent(user_agent) if user_agent else None,
        "one_time": one_time
    }

    if redis_client is not None:
        encrypted = encrypt_payload(payload)
        redis_key = f"{REDIS_PREFIX}{_hash_token(token)}"
        await redis_client.set(redis_key, encrypted, ex=ttl_seconds)

    return token


async def exchange_url_token_for_session(
    redis_client: Any,
    url_token: str,
    user_agent: Optional[str] = None
) -> Optional[str]:
    """
    Intercambia un token inicial de URL por una nueva cookie de sesión vinculada al dispositivo
    e invalida el token original si era de un solo uso (One-Time Token Rotation).
    """
    if not url_token or not redis_client:
        return None
    old_key = f"{REDIS_PREFIX}{_hash_token(url_token)}"
    raw = await redis_client.get(old_key)
    if not raw:
        return None
    if isinstance(raw, bytes):
        raw = raw.decode("utf-8")
    data = decrypt_payload(raw)
    if not data:
        return None

    # Invalidar token de URL original para que no pueda reutilizarse si alguien reenvía el link
    if data.get("one_time"):
        await redis_client.delete(old_key)

    # Emitir nuevo token de sesión vinculado al User-Agent de este navegador
    new_token = f"wv_{secrets.token_urlsafe(24)}"
    data["ua_hash"] = _hash_user_agent(user_agent)
    data["one_time"] = False
    new_key = f"{REDIS_PREFIX}{_hash_token(new_token)}"
    await redis_client.set(new_key, encrypt_payload(data), ex=DEFAULT_TTL_SECONDS)
    return new_token


async def resolve_webview_session(
    redis_client: Any,
    token: Optional[str],
    user_agent: Optional[str] = None
) -> Optional[Dict[str, Any]]:
    """Valida token en Redis, descifra con Fernet y verifica Device Binding (User-Agent)."""
    if not token or not redis_client:
        return None
    try:
        redis_key = f"{REDIS_PREFIX}{_hash_token(token)}"
        raw = await redis_client.get(redis_key)
        if not raw:
            return None
        if isinstance(raw, bytes):
            raw = raw.decode("utf-8")
        data = decrypt_payload(raw)
        if not data:
            return None

        # Verificar Device Binding si la sesión fue vinculada a un navegador
        stored_ua = data.get("ua_hash")
        if stored_ua and user_agent:
            incoming_ua = _hash_user_agent(user_agent)
            if not hmac.compare_digest(stored_ua, incoming_ua):
                logger.warning("Intento de replay de cookie desde otro dispositivo/User-Agent bloqueado!")
                return None

        # Renovar TTL deslizante
        await redis_client.expire(redis_key, DEFAULT_TTL_SECONDS)
        return data
    except Exception as e:
        logger.warning(f"Error resolviendo sesión Webview cifrada: {e}")
        return None


async def revoke_webview_session(redis_client: Any, token: Optional[str]) -> bool:
    """Revoca inmediatamente una sesión eliminándola de Redis."""
    if not token or not redis_client:
        return False
    try:
        await redis_client.delete(f"{REDIS_PREFIX}{_hash_token(token)}")
        return True
    except Exception:
        return False


async def check_rate_limit(redis_client: Any, client_ip: str, limit: int = 80, window_seconds: int = 60) -> bool:
    """Rate limiter en Redis (retorna True si está permitido, False si excedió el límite)."""
    if not redis_client or not client_ip:
        return True
    try:
        key = f"{RATE_LIMIT_PREFIX}{hashlib.sha256(client_ip.encode()).hexdigest()[:16]}"
        count = await redis_client.incr(key)
        if count == 1:
            await redis_client.expire(key, window_seconds)
        return count <= limit
    except Exception:
        return True
