"""
Webview Auth Service
Genera y valida tokens opacos seguros en Redis (TTL 2h) y cookies HttpOnly
para evitar exponer el número de teléfono o rol del usuario en la URL del Webview.
"""
import json
import logging
import secrets
from typing import Optional, Dict, Any
from sqlalchemy import select
from sqlalchemy.ext.asyncio import AsyncSession

from app.db.tables import BusinessContact

logger = logging.getLogger("chatbot-api.services.webview_auth")

COOKIE_NAME = "castor_wv_session"
REDIS_PREFIX = "wv_session:"
DEFAULT_TTL_SECONDS = 7200  # 2 horas

ROLE_LABELS = {
    "client": "Cliente",
    "supplier": "Proveedor",
    "seller": "Asesor Comercial"
}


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
        # Coincidencia por los últimos 9 dígitos (ej. 0984407038 vs 593984407038)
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
    ttl_seconds: int = DEFAULT_TTL_SECONDS
) -> str:
    """Crea un token opaco aleatorio en Redis asociado al teléfono y rol del usuario."""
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
        "sucursal": profile.get("sucursal", sucursal or "Centro")
    }

    if redis_client is not None:
        await redis_client.set(f"{REDIS_PREFIX}{token}", json.dumps(payload), ex=ttl_seconds)

    return token


async def resolve_webview_session(
    redis_client: Any,
    token: Optional[str]
) -> Optional[Dict[str, Any]]:
    """Valida el token opaco en Redis y retorna la sesión segura del usuario."""
    if not token or not redis_client:
        return None
    try:
        raw = await redis_client.get(f"{REDIS_PREFIX}{token}")
        if not raw:
            return None
        if isinstance(raw, bytes):
            raw = raw.decode("utf-8")
        data = json.loads(raw)
        # Renovar TTL deslizante para que no se corte mientras navega
        await redis_client.expire(f"{REDIS_PREFIX}{token}", DEFAULT_TTL_SECONDS)
        return data
    except Exception as e:
        logger.warning(f"Error resolviendo sesión Webview: {e}")
        return None
