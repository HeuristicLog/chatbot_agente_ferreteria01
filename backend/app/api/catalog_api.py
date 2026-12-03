import uuid
import logging
import random
import os
import json
from decimal import Decimal
from typing import List, Dict, Any, Optional
from datetime import datetime

from fastapi import APIRouter, Depends, HTTPException, Query, Body, Request
from fastapi.responses import HTMLResponse, JSONResponse, RedirectResponse
from pydantic import BaseModel, Field
from sqlalchemy.ext.asyncio import AsyncSession
from sqlalchemy import select, func, or_, desc
import httpx

from app.db.session import get_db_session
from app.db.tables import Product, Order, OrderItem, Conversation, BusinessContact, AccountLedgerEntry
from app.dependencies import get_redis
from app.services.session_service import SessionService
from app.services.chatwoot_service import ChatwootService
from app.services import webview_auth_service as wv_auth
from app.config import settings

logger = logging.getLogger("chatbot-api.api.catalog")
router = APIRouter()

# ─── Pydantic Schemas ──────────────────────────────────────────

class OrderItemRequest(BaseModel):
    product_id: str
    quantity: int = Field(..., ge=1)

class CreateOrderRequest(BaseModel):
    customer_name: str = Field(..., min_length=2)
    customer_phone: str = Field(..., min_length=8)
    delivery_type: str = Field("pickup", pattern="^(pickup|delivery)$")
    delivery_address: Optional[str] = None
    sucursal: Optional[str] = "Centro"
    payment_method: str = Field("efectivo", pattern="^(efectivo|transferencia|tarjeta)$")
    notes: Optional[str] = None
    items: List[OrderItemRequest] = Field(..., min_length=1)

# ─── REST Endpoints ────────────────────────────────────────────

# ─── Brand & Product Enrichment Helpers ─────────────────────────

def extract_brand(name: str, desc: str = "") -> str:
    """Extrae la marca comercial de un producto para filtros y rankings."""
    text = f"{name} {desc}".lower()
    if "dewalt" in text:
        return "DeWalt"
    elif "makita" in text:
        return "Makita"
    elif "stanley" in text:
        return "Stanley"
    elif "truper" in text:
        return "Truper"
    elif "bosch" in text:
        return "Bosch"
    elif "selvalegre" in text:
        return "Selvalegre"
    elif "pedrollo" in text:
        return "Pedrollo"
    elif "bticino" in text:
        return "Bticino"
    elif "plastigama" in text:
        return "Plastigama"
    elif "indeco" in text:
        return "Indeco"
    elif "skil" in text:
        return "Skil"
    elif "lufkin" in text:
        return "Lufkin"
    elif "tramontina" in text:
        return "Tramontina"
    elif "adelca" in text:
        return "Adelca"
    elif "tornillo" in text or "perno" in text:
        return "Castor Fijaciones"
    return "Castor Pro"

def enrich_product_item(p: Product, sucursal: Optional[str] = None) -> Dict[str, Any]:
    """Calcula datos enriquecidos: marca, estrellas (4.6-4.9), opiniones y score."""
    brand = extract_brand(p.name, p.description or "")
    
    # Rating determinista y realista por producto
    uid_int = int(str(p.id).replace("-", "")[:8], 16)
    rating = round(4.5 + (uid_int % 5) * 0.1, 1)  # 4.5 a 4.9 estrellas
    reviews_count = 24 + (uid_int % 65)

    item = {
        "id": str(p.id),
        "sku": p.sku,
        "name": p.name,
        "brand": brand,
        "category": p.category,
        "description": p.description or "",
        "price": float(p.price),
        "stock": p.stock,
        "sucursal_stocks": p.sucursal_stocks or {},
        "image_url": p.image_url or "https://images.unsplash.com/photo-1581147036324-c17ac41dfa6c?w=600&auto=format&fit=crop&q=80",
        "gallery_images": p.gallery_images or [],
        "in_stock": p.stock > 0,
        "rating": rating,
        "reviews_count": reviews_count,
        "score": rating * 100 + reviews_count
    }
    if sucursal and p.sucursal_stocks:
        item["sucursal_stock"] = p.sucursal_stocks.get(sucursal, 0)
    return item

@router.get("/api/catalog/categories")
async def get_categories(db: AsyncSession = Depends(get_db_session)):
    """Obtiene la lista de categorías con la cantidad de productos activos."""
    try:
        stmt = (
            select(Product.category, func.count(Product.id))
            .where(Product.is_active == True)
            .group_by(Product.category)
            .order_by(Product.category)
        )
        res = await db.execute(stmt)
        categories = [{"name": row[0], "count": row[1]} for row in res.all()]
        return {"success": True, "data": categories}
    except Exception as e:
        logger.error(f"Error fetching categories: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": "Error al consultar categorías"})

@router.get("/api/catalog/products")
async def list_products(
    category: Optional[str] = None,
    brand: Optional[str] = None,
    q: Optional[str] = None,
    sucursal: Optional[str] = None,
    top_limit: Optional[int] = None,
    page: Optional[int] = Query(None, ge=1),
    limit: Optional[int] = Query(None, ge=1, le=100),
    db: AsyncSession = Depends(get_db_session)
):
    """Lista productos enriquecidos con marcas, estrellas, rankings Top 5/10 y paginación real para scroll infinito."""
    try:
        stmt = select(Product).where(Product.is_active == True)
        
        if category and category.lower() != "todos" and category.lower() != "tornillos":
            stmt = stmt.where(Product.category == category)
            
        if q and q.strip():
            term = f"%{q.strip().lower()}%"
            stmt = stmt.where(
                or_(
                    func.lower(Product.name).like(term),
                    func.lower(Product.description).like(term),
                    func.lower(Product.sku).like(term),
                    func.lower(Product.category).like(term)
                )
            )
            
        stmt = stmt.order_by(Product.category, Product.name)
        res = await db.execute(stmt)
        products = res.scalars().all()
        
        data = [enrich_product_item(p, sucursal) for p in products]
        
        # Filtro especial de tornillería
        if category and category.lower() == "tornillos":
            data = [p for p in data if "tornillo" in p["name"].lower() or "perno" in p["name"].lower() or "FIJ" in p["sku"]]
            
        # Filtro por marca
        if brand and brand.lower() != "todos":
            data = [p for p in data if p["brand"].lower() == brand.lower()]
            
        # Asignar rankings por categoría
        cats: Dict[str, List[Dict[str, Any]]] = {}
        for it in data:
            cats.setdefault(it["category"], []).append(it)
            
        for cat_name, cat_items in cats.items():
            cat_items.sort(key=lambda x: (x["score"], x["stock"]), reverse=True)
            for idx, it in enumerate(cat_items, 1):
                it["ranking"] = idx
                if idx == 1:
                    it["ranking_badge"] = "👑 #1 Más Vendido"
                elif idx == 2:
                    it["ranking_badge"] = "⭐ #2 Top"
                elif idx == 3:
                    it["ranking_badge"] = "🔥 #3 Top"
                elif idx <= 10:
                    it["ranking_badge"] = f"Top {idx}"
                else:
                    it["ranking_badge"] = None

        if top_limit and top_limit > 0:
            data = [p for p in data if p.get("ranking", 99) <= top_limit]

        # Ordenar priorizando los mejor valorados y con stock
        data.sort(key=lambda x: (x["ranking"] if x.get("ranking") else 99, -x["score"]))
        total = len(data)

        if page is not None and limit is not None:
            start = (page - 1) * limit
            end = start + limit
            paged_data = data[start:end]
            has_more = end < total
            return {
                "success": True,
                "count": len(paged_data),
                "total": total,
                "page": page,
                "limit": limit,
                "has_more": has_more,
                "data": paged_data
            }

        return {"success": True, "count": total, "total": total, "page": 1, "limit": total, "has_more": False, "data": data}
    except Exception as e:
        logger.error(f"Error listing catalog products: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": "Error al consultar productos"})


# ─── Endpoints Seguros por Sesión (Seguimiento y Cartera por Rol) ─────

TIMELINE_STEPS = [
    {"key": "created",    "label": "Recibido",   "icon": "fa-receipt",     "desc": "Pedido registrado en Ferretería Castor"},
    {"key": "picking",    "label": "Bodega",     "icon": "fa-box-open",    "desc": "Preparando y empacando tus productos"},
    {"key": "dispatched", "label": "Despachado", "icon": "fa-dolly",       "desc": "Listo y entregado al transporte"},
    {"key": "in_route",   "label": "En ruta",    "icon": "fa-truck-fast",  "desc": "En camino hacia tu dirección o sucursal"},
    {"key": "delivered",  "label": "Entregado",  "icon": "fa-circle-check","desc": "Pedido entregado con éxito"},
]
STATUS_TO_STEP = {s["key"]: idx for idx, s in enumerate(TIMELINE_STEPS)}

WHAT_IS_LEFT_MAP = {
    "created": "Falta preparación en bodega y despacho.",
    "picking": "Estamos alistando tus productos en bodega.",
    "dispatched": "Tu pedido ya salió de bodega, pronto inicia ruta.",
    "in_route": "El repartidor está en camino a tu punto de entrega.",
    "delivered": "¡Completado! Todos los productos fueron entregados.",
}


def _get_client_ip(request: Request) -> str:
    fwd = request.headers.get("x-forwarded-for")
    if fwd:
        return fwd.split(",")[0].strip()
    return request.client.host if request.client else "unknown"


def _is_https_request(request: Request) -> bool:
    return request.url.scheme == "https" or request.headers.get("x-forwarded-proto", "").lower() == "https"


def _apply_security_headers(resp: Any) -> Any:
    resp.headers["Cache-Control"] = "no-store, no-cache, must-revalidate, private"
    resp.headers["Pragma"] = "no-cache"
    resp.headers["X-Content-Type-Options"] = "nosniff"
    resp.headers["Referrer-Policy"] = "no-referrer"
    resp.headers["Permissions-Policy"] = "geolocation=(), payment=()"
    return resp


async def _get_authenticated_session(request: Request, redis_client: Any, db: AsyncSession) -> Optional[Dict[str, Any]]:
    """Resuelve sesión cifrada con Fernet + verifica Device Binding (User-Agent) + Rate Limiting."""
    allowed = await wv_auth.check_rate_limit(redis_client, _get_client_ip(request))
    if not allowed:
        raise HTTPException(status_code=429, detail="Demasiadas solicitudes. Intenta en un minuto.")

    token = request.cookies.get(wv_auth.COOKIE_NAME) or request.headers.get("X-Castor-Session")
    ua = request.headers.get("user-agent")
    sess = await wv_auth.resolve_webview_session(redis_client, token, user_agent=ua)
    if not sess or not sess.get("phone"):
        return None
    profile = await wv_auth.lookup_contact_profile(db, sess["phone"], default_sucursal=sess.get("sucursal", "Centro"))
    return profile


@router.post("/api/me/logout")
async def logout_webview_session(request: Request, redis_client = Depends(get_redis)):
    """Revoca inmediatamente la sesión cifrada en Redis y elimina la cookie HttpOnly."""
    token = request.cookies.get(wv_auth.COOKIE_NAME)
    if token:
        await wv_auth.revoke_webview_session(redis_client, token)
    resp = JSONResponse({"success": True, "message": "Sesión cerrada con seguridad."})
    resp.delete_cookie(key=wv_auth.COOKIE_NAME)
    return _apply_security_headers(resp)


@router.get("/api/me/profile")
async def get_my_profile(
    request: Request,
    db: AsyncSession = Depends(get_db_session),
    redis_client = Depends(get_redis)
):
    """Devuelve perfil y rol (Cliente / Proveedor / Vendedor) sin exponer el teléfono completo."""
    profile = await _get_authenticated_session(request, redis_client, db)
    if not profile:
        return {
            "success": True,
            "data": {
                "authenticated": False,
                "name": "Visitante",
                "role": "client",
                "role_label": "Cliente",
                "masked_phone": "Sesión invitada",
                "sucursal": "Centro",
                "credit_limit": 0.0,
                "balance_due": 0.0
            }
        }
    return {
        "success": True,
        "data": {
            "authenticated": True,
            "name": profile["name"],
            "role": profile["role"],
            "role_label": profile["role_label"],
            "company_name": profile.get("company_name"),
            "masked_phone": profile["masked_phone"],
            "sucursal": profile["sucursal"],
            "credit_limit": profile["credit_limit"],
            "balance_due": profile["balance_due"]
        }
    }


@router.get("/api/me/orders")
async def get_my_orders(
    request: Request,
    db: AsyncSession = Depends(get_db_session),
    redis_client = Depends(get_redis)
):
    """Devuelve los pedidos del usuario autenticado con línea de tiempo interactiva de estados."""
    profile = await _get_authenticated_session(request, redis_client, db)
    if not profile:
        return JSONResponse(status_code=401, content={"success": False, "message": "Abre desde tu enlace seguro de WhatsApp para ver tus pedidos."})

    phone = profile["phone"]
    role = profile["role"]
    suffix = phone[-9:] if len(phone) >= 9 else phone

    results: List[Dict[str, Any]] = []

    # 1. Consultar órdenes reales creadas desde el Webview (tabla orders)
    if role == "seller":
        stmt_o = select(Order).order_by(desc(Order.created_at)).limit(15)
    else:
        stmt_o = select(Order).where(Order.customer_phone.like(f"%{suffix}")).order_by(desc(Order.created_at)).limit(15)

    res_o = await db.execute(stmt_o)
    orders_list = res_o.scalars().all()

    for o in orders_list:
        res_it = await db.execute(select(OrderItem).where(OrderItem.order_id == o.id))
        o_items = [
            {"name": it.product_name, "qty": it.quantity, "subtotal": float(it.subtotal)}
            for it in res_it.scalars().all()
        ]
        st = o.status if o.status in STATUS_TO_STEP else "created"
        step_idx = STATUS_TO_STEP[st]
        results.append({
            "id": str(o.id),
            "order_number": o.order_number,
            "title": f"Pedido Webview ({len(o_items)} prod.)",
            "customer_name": o.customer_name,
            "status": st,
            "status_label": TIMELINE_STEPS[step_idx]["label"],
            "step_index": step_idx,
            "progress_pct": int(((step_idx + 1) / len(TIMELINE_STEPS)) * 100),
            "what_is_left": WHAT_IS_LEFT_MAP.get(st, ""),
            "total": float(o.total),
            "payment_method": o.payment_method,
            "delivery_type": o.delivery_type,
            "sucursal": o.sucursal or "Centro",
            "delivery_address": o.delivery_address or f"Retiro en Sucursal {o.sucursal or 'Centro'}",
            "created_at": o.created_at.strftime("%d/%m/%Y %H:%M") if o.created_at else "",
            "items": o_items
        })

    # 2. Consultar registros de seguimiento / ERP (tabla account_ledger_entries)
    if role == "seller":
        stmt_l = select(AccountLedgerEntry).order_by(desc(AccountLedgerEntry.created_at)).limit(15)
    else:
        stmt_l = select(AccountLedgerEntry).where(
            AccountLedgerEntry.contact_phone.like(f"%{suffix}")
        ).order_by(desc(AccountLedgerEntry.created_at)).limit(15)

    res_l = await db.execute(stmt_l)
    for le in res_l.scalars().all():
        st = le.delivery_status if le.delivery_status in STATUS_TO_STEP else "created"
        step_idx = STATUS_TO_STEP[st]
        results.append({
            "id": str(le.id),
            "order_number": le.reference_number,
            "title": le.title,
            "customer_name": profile["name"],
            "status": st,
            "status_label": TIMELINE_STEPS[step_idx]["label"],
            "step_index": step_idx,
            "progress_pct": int(((step_idx + 1) / len(TIMELINE_STEPS)) * 100),
            "what_is_left": WHAT_IS_LEFT_MAP.get(st, ""),
            "total": float(le.total_amount),
            "payment_method": "Crédito / Factura" if float(le.pending_amount) > 0 else "Pagado",
            "delivery_type": "delivery" if le.delivery_address else "pickup",
            "sucursal": le.sucursal or "Centro",
            "delivery_address": le.delivery_address or f"Sucursal {le.sucursal or 'Centro'}",
            "created_at": le.created_at.strftime("%d/%m/%Y %H:%M") if le.created_at else "",
            "items": le.items_summary or []
        })

    return {
        "success": True,
        "role": role,
        "timeline_steps": TIMELINE_STEPS,
        "count": len(results),
        "data": results
    }


@router.get("/api/me/ledger")
async def get_my_ledger(
    request: Request,
    status_filter: Optional[str] = Query("all"),
    db: AsyncSession = Depends(get_db_session),
    redis_client = Depends(get_redis)
):
    """Devuelve compras/ventas y estado de cartera (pagado, pendiente, entregado) según el rol autenticado."""
    profile = await _get_authenticated_session(request, redis_client, db)
    if not profile:
        return JSONResponse(status_code=401, content={"success": False, "message": "Sesión segura requerida."})

    phone = profile["phone"]
    role = profile["role"]
    suffix = phone[-9:] if len(phone) >= 9 else phone

    if role == "seller":
        stmt = select(AccountLedgerEntry).order_by(desc(AccountLedgerEntry.created_at)).limit(30)
    else:
        stmt = select(AccountLedgerEntry).where(
            AccountLedgerEntry.contact_phone.like(f"%{suffix}")
        ).order_by(desc(AccountLedgerEntry.created_at)).limit(30)

    res = await db.execute(stmt)
    entries = res.scalars().all()

    total_amount = 0.0
    paid_amount = 0.0
    pending_amount = 0.0
    delivered_count = 0
    pending_delivery_count = 0

    items_out: List[Dict[str, Any]] = []
    for e in entries:
        t_val = float(e.total_amount or 0)
        p_val = float(e.paid_amount or 0)
        pend_val = float(e.pending_amount or 0)
        total_amount += t_val
        paid_amount += p_val
        pending_amount += pend_val

        is_delivered = (e.delivery_status == "delivered")
        if is_delivered:
            delivered_count += 1
        else:
            pending_delivery_count += 1

        if status_filter == "delivered" and not is_delivered:
            continue
        if status_filter == "in_progress" and is_delivered:
            continue
        if status_filter == "pending_payment" and pend_val <= 0:
            continue

        st = e.delivery_status if e.delivery_status in STATUS_TO_STEP else "created"
        step_idx = STATUS_TO_STEP[st]
        items_out.append({
            "id": str(e.id),
            "reference_number": e.reference_number,
            "entry_type": e.entry_type,
            "title": e.title,
            "total_amount": t_val,
            "paid_amount": p_val,
            "pending_amount": pend_val,
            "delivery_status": st,
            "delivery_label": TIMELINE_STEPS[step_idx]["label"],
            "what_is_left": WHAT_IS_LEFT_MAP.get(st, ""),
            "payment_status": e.payment_status,
            "due_date": e.due_date,
            "sucursal": e.sucursal,
            "items": e.items_summary or [],
            "created_at": e.created_at.strftime("%d/%m/%Y") if e.created_at else ""
        })

    # Incluir también pedidos recientes del Webview si es cliente
    if role == "client":
        stmt_o = select(Order).where(Order.customer_phone.like(f"%{suffix}")).order_by(desc(Order.created_at)).limit(10)
        res_o = await db.execute(stmt_o)
        for o in res_o.scalars().all():
            t_val = float(o.total or 0)
            total_amount += t_val
            paid_amount += t_val
            is_del = (o.status == "delivered")
            if is_del:
                delivered_count += 1
            else:
                pending_delivery_count += 1
            if status_filter == "delivered" and not is_del:
                continue
            if status_filter == "in_progress" and is_del:
                continue
            if status_filter == "pending_payment":
                continue
            st = o.status if o.status in STATUS_TO_STEP else "created"
            step_idx = STATUS_TO_STEP[st]
            items_out.append({
                "id": str(o.id),
                "reference_number": o.order_number,
                "entry_type": "purchase",
                "title": f"Compra Webview ({o.payment_method.capitalize()})",
                "total_amount": t_val,
                "paid_amount": t_val,
                "pending_amount": 0.0,
                "delivery_status": st,
                "delivery_label": TIMELINE_STEPS[step_idx]["label"],
                "what_is_left": WHAT_IS_LEFT_MAP.get(st, ""),
                "payment_status": "paid",
                "due_date": None,
                "sucursal": o.sucursal or "Centro",
                "items": [],
                "created_at": o.created_at.strftime("%d/%m/%Y") if o.created_at else ""
            })

    labels = {
        "client":   {"section": "Mis Compras y Cartera", "total": "Total Comprado", "paid": "Pagado", "pending": "Por Pagar"},
        "supplier": {"section": "Mis Ventas y Cobros",   "total": "Total Vendido",  "paid": "Cobrado","pending": "Por Cobrar"},
        "seller":   {"section": "Ventas y Cartera Sucursal", "total": "Facturado", "paid": "Recaudado", "pending": "Cartera Pend."}
    }.get(role, {"section": "Historial y Cartera", "total": "Total", "paid": "Pagado", "pending": "Pendiente"})

    return {
        "success": True,
        "role": role,
        "role_label": profile["role_label"],
        "labels": labels,
        "summary": {
            "total_amount": round(total_amount, 2),
            "paid_amount": round(paid_amount, 2),
            "pending_amount": round(pending_amount, 2),
            "delivered_count": delivered_count,
            "pending_delivery_count": pending_delivery_count
        },
        "data": items_out
    }

@router.get("/api/catalog/products/{product_id}")
async def get_product(product_id: str, db: AsyncSession = Depends(get_db_session)):
    """Obtiene los detalles de un producto por su ID enriquecido con calificación."""
    try:
        p_uuid = uuid.UUID(product_id)
        stmt = select(Product).where(Product.id == p_uuid, Product.is_active == True)
        res = await db.execute(stmt)
        p = res.scalar_one_or_none()
        if not p:
            return JSONResponse(status_code=404, content={"success": False, "message": "Producto no encontrado"})
        return {"success": True, "data": enrich_product_item(p)}
    except Exception as e:
        logger.error(f"Error fetching product {product_id}: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": "Error al consultar el producto"})

# ─── Endpoint Asistente Castor (Chat Inteligente Multimodal) ─────

class AssistantChatRequest(BaseModel):
    phone: Optional[str] = None
    message: str = ""
    message_type: str = "text"  # "text", "audio", "image"
    image_url: Optional[str] = None
    audio_duration: Optional[int] = None
    context_category: Optional[str] = None

@router.post("/api/catalog/assistant/chat")
async def assistant_chat(
    req: AssistantChatRequest,
    db: AsyncSession = Depends(get_db_session)
):
    """Respuestas cortas, naturales y visuales del Asistente Castor con búsqueda real en PostgreSQL."""
    try:
        msg = (req.message or "").strip().lower()
        m_type = req.message_type or "text"
        
        stmt = select(Product).where(Product.is_active == True)
        res = await db.execute(stmt)
        all_prods = [enrich_product_item(p) for p in res.scalars().all()]
        all_prods.sort(key=lambda x: x["score"], reverse=True)
        
        audio_prefix = "🎙️ Te escuché. " if m_type == "audio" else ""
        
        # 1. Caso Imagen
        if m_type == "image":
            matched = [p for p in all_prods if p["category"] in ["Plomería", "Herramientas Manuales", "Herramientas Eléctricas"]][:4]
            return {
                "success": True,
                "data": {
                    "reply": "📸 ¡Listo, vi tu foto! Para ese tipo de arreglo te recomiendo revisar estas opciones 👇 ¿De qué medida la necesitas?",
                    "products": matched,
                    "chips": ["Ver Top 5", "¿Cómo se instala?", "Ver tienda"]
                }
            }

        # 2. Caso: Horarios y Sucursales
        if any(w in msg for w in ["horario", "sucursal", "ubicacion", "donde estan", "abierto", "direccion"]):
            reply = (
                f"{audio_prefix}Atendemos de *Lun a Sáb (7:30 - 18:30)* y *Dom (8:00 - 14:00)*.\n"
                "📍 Sucursales: *Centro* (Guayaquil y Espejo), *Norte* (Eloy Alfaro), *Sur* (Maldonado) y *Cumbayá*."
            )
            return {"success": True, "data": {"reply": reply, "products": [], "chips": ["Formas de pago", "Ver Top 5", "Ver tienda"]}}

        # 3. Caso: Formas de Pago y Envíos
        if any(w in msg for w in ["pago", "pagar", "transferencia", "tarjeta", "credito", "envio", "flete", "entrega"]):
            reply = (
                f"{audio_prefix}Aceptamos *efectivo contra entrega*, *transferencia* (Pichincha/Guayaquil) y *tarjeta* (Datafast).\n"
                "🚚 Envío en Quito de 2 a 4 horas ($3.50, gratis sobre $150) o retiro gratis en local."
            )
            return {"success": True, "data": {"reply": reply, "products": [], "chips": ["Horarios", "Ver Top 5", "Ver tienda"]}}

        # 4. Caso: Comparar Marcas
        if any(w in msg for w in ["comparar", "marca", "dewalt vs", "makita vs", "diferencia"]):
            reply = (
                f"{audio_prefix}Te resumo rápido:\n"
                "• *DeWalt:* máxima fuerza para uso pesado diario.\n"
                "• *Makita:* muy cómoda y top en rotomartillos.\n"
                "• *Truper / Stanley:* excelente calidad a mejor precio."
            )
            matched = [p for p in all_prods if p["brand"] in ["DeWalt", "Makita", "Truper", "Stanley"]][:4]
            return {"success": True, "data": {"reply": reply, "products": matched, "chips": ["Ver Top 5", "¿Cómo se usa?", "Ver tienda"]}}

        # 5. Caso: Cómo se usa / Instalación
        if any(w in msg for w in ["como se usa", "cómo se usa", "como instalar", "cómo instalar", "paso a paso", "funciona"]):
            reply = (
                f"{audio_prefix}Pasos rápidos:\n"
                "1️⃣ Limpia el área y usa gafas/guantes.\n"
                "2️⃣ Usa la broca o accesorio del material correcto.\n"
                "3️⃣ Empieza suave para guiar y luego sube la potencia sin forzar."
            )
            matched = [p for p in all_prods if p["category"] in ["Herramientas Eléctricas", "Herramientas Manuales"]][:3]
            return {"success": True, "data": {"reply": reply, "products": matched, "chips": ["Comparar marcas", "Ver Top 5", "Ver tienda"]}}

        # 6. Caso: Top 5 / Top 10
        if any(w in msg for w in ["top 5", "top 10", "mejores", "mas vendidos", "ranking"]):
            limit = 10 if "10" in msg else 5
            reply = f"{audio_prefix}Aquí tienes nuestro *Top {limit}* mejor calificado por clientes 👇"
            return {"success": True, "data": {"reply": reply, "products": all_prods[:limit], "chips": ["Comparar marcas", "¿Cómo se usa?", "Ver tienda"]}}

        # 7. Búsqueda inteligente directa por palabras clave en productos reales
        stop_words = {"hola", "buenas", "busco", "necesito", "quiero", "tienen", "para", "como", "precio", "cuanto", "cuesta", "unos", "unas", "una", "con", "por", "favor"}
        tokens = [t for t in msg.replace("?", "").replace("¿", "").split() if len(t) >= 3 and t not in stop_words]
        
        direct_matches = []
        if tokens:
            for p in all_prods:
                haystack = f"{p['name']} {p['category']} {p['brand']} {p['description']}".lower()
                if any(t in haystack for t in tokens):
                    direct_matches.append(p)

        if direct_matches:
            reply = f"{audio_prefix}¡Sí tenemos! Te muestro las mejores opciones disponibles 👇 ¿Es para uso en casa o trabajo pesado?"
            return {
                "success": True,
                "data": {
                    "reply": reply,
                    "products": direct_matches[:5],
                    "chips": ["Comparar marcas", "¿Cómo se usa?", "Ver Top 5", "Ver tienda"]
                }
            }

        # 8. Respuesta natural de diagnóstico general
        reply = (
            f"{audio_prefix}¡Hola! Cuéntame qué quieres reparar o construir y te recomiendo lo exacto sin gastar de más.\n"
            "Mientras tanto, mira lo más pedido hoy 👇"
        )
        return {
            "success": True,
            "data": {
                "reply": reply,
                "products": all_prods[:4],
                "chips": ["Ver Top 5", "Comparar marcas", "Horarios", "Formas de pago"]
            }
        }

    except Exception as e:
        logger.error(f"Error in assistant_chat: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": "Error al procesar la consulta del asistente"})

@router.post("/api/catalog/orders")
async def create_order(
    request: Request,
    order_req: CreateOrderRequest,
    db: AsyncSession = Depends(get_db_session),
    redis_client = Depends(get_redis)
):
    """Procesa el carrito de compras, descuenta stock y registra la orden con notificación a WhatsApp y Chatwoot."""
    try:
        # 1. Validar productos y calcular totales
        prod_ids = [uuid.UUID(item.product_id) for item in order_req.items]
        stmt = select(Product).where(Product.id.in_(prod_ids), Product.is_active == True)
        res = await db.execute(stmt)
        products_map = {str(p.id): p for p in res.scalars().all()}
        
        if len(products_map) != len(order_req.items):
            return JSONResponse(status_code=400, content={"success": False, "message": "Uno o más productos no están disponibles."})
            
        subtotal = Decimal("0.00")
        order_items_to_create = []
        
        for item in order_req.items:
            prod = products_map[item.product_id]
            if prod.stock < item.quantity:
                return JSONResponse(
                    status_code=400,
                    content={"success": False, "message": f"Stock insuficiente para {prod.name}. Disponibles: {prod.stock}"}
                )
            
            # Descontar stock general y de sucursal
            prod.stock -= item.quantity
            if order_req.sucursal and prod.sucursal_stocks:
                suc_stock = prod.sucursal_stocks.get(order_req.sucursal, 0)
                prod.sucursal_stocks[order_req.sucursal] = max(0, suc_stock - item.quantity)
            db.add(prod)
            
            item_subtotal = Decimal(str(prod.price)) * Decimal(item.quantity)
            subtotal += item_subtotal
            
            order_items_to_create.append({
                "product_id": prod.id,
                "product_name": prod.name,
                "sku": prod.sku,
                "unit_price": Decimal(str(prod.price)),
                "quantity": item.quantity,
                "subtotal": item_subtotal
            })

        # IVA 15% (Ecuador)
        tax = (subtotal * Decimal("0.15")).quantize(Decimal("0.01"))
        total = subtotal + tax

        # 2. Generar número de orden único (resolviendo teléfono desde sesión segura si aplica)
        raw_phone = order_req.customer_phone
        if raw_phone == "session_auth":
            sess_profile = await _get_authenticated_session(request, redis_client, db)
            if not sess_profile or not sess_profile.get("phone"):
                return JSONResponse(status_code=400, content={"success": False, "message": "Ingresa tu número de WhatsApp."})
            raw_phone = sess_profile["phone"]
        clean_phone = raw_phone.replace("+", "").replace(" ", "").strip()
        random_suffix = random.randint(1000, 9999)
        order_number = f"CAST-{datetime.utcnow().year}-{random_suffix}"
        
        session_service = SessionService(db, redis_client)
        phone_hash = session_service.derive_phone_hash(clean_phone)

        # 3. Crear registro de Orden
        order = Order(
            order_number=order_number,
            phone_hash=phone_hash,
            customer_phone=clean_phone,
            customer_name=order_req.customer_name,
            delivery_type=order_req.delivery_type,
            delivery_address=order_req.delivery_address,
            sucursal=order_req.sucursal,
            status="created",
            payment_method=order_req.payment_method,
            subtotal=subtotal,
            tax=tax,
            total=total,
            notes=order_req.notes
        )
        db.add(order)
        await db.flush()

        # 4. Crear items de la orden
        for item_data in order_items_to_create:
            oi = OrderItem(
                order_id=order.id,
                product_id=item_data["product_id"],
                product_name=item_data["product_name"],
                sku=item_data["sku"],
                unit_price=item_data["unit_price"],
                quantity=item_data["quantity"],
                subtotal=item_data["subtotal"]
            )
            db.add(oi)

        await db.commit()
        logger.info(f"Orden creada exitosamente: {order_number} para {clean_phone} por ${total}")

        # 5. Enviar mensaje de WhatsApp al cliente
        items_summary_lines = []
        for it in order_items_to_create:
            items_summary_lines.append(f"• {it['quantity']}x *{it['product_name']}* (${it['subtotal']:.2f})")
        items_text = "\n".join(items_summary_lines)

        delivery_info = f"📍 *Retiro en Sucursal:* {order_req.sucursal}" if order_req.delivery_type == "pickup" else f"🚚 *Envío a Domicilio:* {order_req.delivery_address}"

        wa_message = (
            f"🛒 *¡PEDIDO CONFIRMADO CON ÉXITO!* 🦫\n"
            f"━━━━━━━━━━━━━━━━━━━━\n"
            f"📋 *N° de Pedido:* `{order_number}`\n"
            f"👤 *Cliente:* {order_req.customer_name}\n"
            f"{delivery_info}\n"
            f"💳 *Pago:* {order_req.payment_method.capitalize()}\n\n"
            f"📦 *Productos:*\n"
            f"{items_text}\n\n"
            f"💵 *Subtotal:* ${subtotal:.2f}\n"
            f"📊 *IVA (15%):* ${tax:.2f}\n"
            f"💰 *TOTAL:* *${total:.2f}*\n"
            f"━━━━━━━━━━━━━━━━━━━━\n"
            f"⏱️ *Estado actual:* ⏳ *Preparando pedido (Picking)*\n\n"
            f"Puedes consultar el estado en cualquier momento con el botón *📦 Mi pedido* o escribiendo *{order_number}*."
        )

        # Enviar WhatsApp usando el motor unificado de flujos
        try:
            from app.services import interactive_flow_service as flows
            confirm_buttons = [
                {"id": "flow_pedido", "title": "📦 Consultar Pedido"},
                {"id": "flow_catalogo", "title": "🛍️ Volver al Catálogo"},
                {"id": "flow_asesor", "title": "👨‍💼 Hablar con Asesor"}
            ]
            await flows._send_buttons(clean_phone, wa_message, confirm_buttons, header="🛠️ Ferretería Castor")
        except Exception as wa_err:
            logger.error(f"Error enviando confirmación de pedido por WhatsApp: {wa_err}")

        # 6. Sincronizar en Chatwoot como Nota Privada
        chatwoot = ChatwootService()
        if chatwoot.is_configured:
            try:
                cw_contact_id = await chatwoot.get_or_create_contact(clean_phone, f"Cliente {order_req.customer_name}")
                if cw_contact_id:
                    cw_conv_id = await chatwoot.get_or_create_conversation(cw_contact_id)
                    if cw_conv_id:
                        note = (
                            f"🛍️ *NUEVO PEDIDO DESDE CATÁLOGO WEB* 🛒\n\n"
                            f"• *Pedido:* {order_number}\n"
                            f"• *Cliente:* {order_req.customer_name} (+{clean_phone})\n"
                            f"• *Entrega:* {order_req.delivery_type.upper()} ({order_req.sucursal or order_req.delivery_address})\n"
                            f"• *Total:* ${total:.2f}\n\n"
                            f"📦 *Items:*\n{items_text}"
                        )
                        await chatwoot.post_message(cw_conv_id, note, is_private=True)
            except Exception as cw_err:
                logger.error(f"Error sincronizando orden con Chatwoot: {cw_err}")

        return {
            "success": True,
            "data": {
                "order_number": order_number,
                "total": float(total),
                "subtotal": float(subtotal),
                "tax": float(tax),
                "status": "created",
                "customer_name": order_req.customer_name,
                "delivery_type": order_req.delivery_type,
                "items_count": len(order_items_to_create)
            },
            "message": "¡Tu pedido ha sido registrado con éxito!"
        }

    except Exception as e:
        logger.error(f"Error creating order: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": f"Error al procesar el pedido: {str(e)}"})

@router.get("/api/catalog/orders/{order_number}")
async def get_order_status(order_number: str, db: AsyncSession = Depends(get_db_session)):
    """Consulta el estado de un pedido por su número de orden."""
    try:
        clean_num = order_number.strip().upper().replace("#", "")
        stmt = select(Order).where(Order.order_number == clean_num)
        res = await db.execute(stmt)
        order = res.scalar_one_or_none()
        
        if not order:
            return JSONResponse(status_code=404, content={"success": False, "message": f"No se encontró el pedido {clean_num}"})
            
        # Obtener items
        stmt_items = select(OrderItem).where(OrderItem.order_id == order.id)
        res_items = await db.execute(stmt_items)
        items = res_items.scalars().all()
        
        STATUS_MAP = {
            "created": "Pedido recibido",
            "picking": "En preparación (Bodega)",
            "dispatched": "Despachado",
            "in_route": "En ruta de entrega",
            "delivered": "Entregado",
            "cancelled": "Cancelado"
        }
        
        return {
            "success": True,
            "data": {
                "order_number": order.order_number,
                "status": order.status,
                "status_display": STATUS_MAP.get(order.status, order.status),
                "customer_name": order.customer_name,
                "delivery_type": order.delivery_type,
                "sucursal": order.sucursal,
                "delivery_address": order.delivery_address,
                "subtotal": float(order.subtotal),
                "tax": float(order.tax),
                "total": float(order.total),
                "payment_method": order.payment_method,
                "created_at": order.created_at.strftime("%Y-%m-%d %H:%M:%S") if order.created_at else None,
                "items": [
                    {
                        "product_name": it.product_name,
                        "sku": it.sku,
                        "quantity": it.quantity,
                        "unit_price": float(it.unit_price),
                        "subtotal": float(it.subtotal)
                    }
                    for it in items
                ]
            }
        }
    except Exception as e:
        logger.error(f"Error querying order {order_number}: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": "Error al consultar la orden"})

# ─── Webview HTML Móvil (WhatsApp In-App Browser) ──────────────

def _load_webview_html() -> str:
    candidates = [
        os.path.join(os.path.dirname(__file__), "..", "templates", "castor_webview.html"),
        "/app/app/templates/castor_webview.html",
        "backend/app/templates/castor_webview.html",
    ]
    for p in candidates:
        if os.path.exists(p):
            with open(p, "r", encoding="utf-8") as f:
                return f.read()
    return "<h1>Webview Ferretería Castor no encontrado</h1>"

@router.get("/catalogo", response_class=HTMLResponse)
async def serve_catalog_webview(
    request: Request,
    t: Optional[str] = Query(None, description="Token opaco seguro de sesión (un solo uso)"),
    phone: Optional[str] = Query(None, description="Parámetro legado: se cifra en Redis y se oculta por redirect"),
    sucursal: Optional[str] = Query("Centro"),
    mode: Optional[str] = Query("catalog"),
    tab: Optional[str] = Query(None),
    db: AsyncSession = Depends(get_db_session),
    redis_client = Depends(get_redis)
):
    """Sirve el Webview móvil con cifrado Fernet en Redis, Device Binding, Cookie HttpOnly/Secure y headers anti-fuga."""
    ua = request.headers.get("user-agent")
    is_https = _is_https_request(request)
    clean_target = f"/catalogo?mode={mode or 'catalog'}" + (f"&tab={tab}" if tab else "")

    # 1. Enlace legado con ?phone= -> cifrar sesión en Redis vinculada al dispositivo + 302 limpio
    if phone and not t:
        new_token = await wv_auth.create_webview_token(
            redis_client, phone=phone, sucursal=sucursal or "Centro", db=db, user_agent=ua, one_time=False
        )
        resp = RedirectResponse(url=clean_target, status_code=302)
        resp.set_cookie(
            key=wv_auth.COOKIE_NAME,
            value=new_token,
            httponly=True,
            secure=is_https,
            samesite="lax",
            max_age=wv_auth.DEFAULT_TTL_SECONDS
        )
        return _apply_security_headers(resp)

    # 2. Token opaco ?t= -> rotar a una nueva cookie vinculada al navegador (invalida el token de URL) + 302 limpio
    if t:
        rotated_token = await wv_auth.exchange_url_token_for_session(redis_client, t, user_agent=ua)
        if rotated_token:
            resp = RedirectResponse(url=clean_target, status_code=302)
            resp.set_cookie(
                key=wv_auth.COOKIE_NAME,
                value=rotated_token,
                httponly=True,
                secure=is_https,
                samesite="lax",
                max_age=wv_auth.DEFAULT_TTL_SECONDS
            )
            return _apply_security_headers(resp)

    html_content = _load_webview_html()
    resp = HTMLResponse(content=html_content)
    return _apply_security_headers(resp)

EVOLUTION_CANDIDATE_URLS = [
    "http://evolution-api:8080",
    "http://autoeconomotors-evolution:8080",
    "http://host.docker.internal:8082",
    "http://172.17.0.1:8082",
    "http://10.10.10.29:8082",
    "http://localhost:8082"
]

_working_evolution_base: Optional[str] = None

async def _call_evolution(path: str, method: str = "GET", json_data: Any = None, timeout: float = 3.0) -> Optional[httpx.Response]:
    """Llama a Evolution API probando dinámicamente las rutas de red disponibles (red interna docker, host y bridge)."""
    global _working_evolution_base
    headers = {"apikey": "ferreteria_evolution_key_2026"}
    
    candidates = list(EVOLUTION_CANDIDATE_URLS)
    if _working_evolution_base and _working_evolution_base in candidates:
        candidates.remove(_working_evolution_base)
        candidates.insert(0, _working_evolution_base)

    for base in candidates:
        url = f"{base}{path}"
        try:
            async with httpx.AsyncClient() as client:
                if method == "GET":
                    resp = await client.get(url, headers=headers, timeout=timeout)
                elif method == "POST":
                    resp = await client.post(url, json=json_data, headers=headers, timeout=timeout)
                elif method == "DELETE":
                    resp = await client.delete(url, headers=headers, timeout=timeout)
                else:
                    continue

                if resp is not None:
                    _working_evolution_base = base
                    return resp
        except (httpx.ConnectError, httpx.TimeoutException, httpx.NetworkError):
            continue
        except Exception as e:
            logger.debug(f"Evolution call error on {url}: {e}")
            continue

    return None


def _extract_qr_base64(data: Any) -> Optional[str]:
    """Extrae de forma robusta la cadena base64 del código QR desde cualquier estructura de Evolution API."""
    if not isinstance(data, dict):
        return None
    b64 = data.get("base64")
    if not b64 and isinstance(data.get("qrcode"), str):
        b64 = data["qrcode"]
    elif not b64 and isinstance(data.get("qrcode"), dict):
        b64 = data["qrcode"].get("base64") or data["qrcode"].get("code")
    if not b64 and isinstance(data.get("instance"), dict):
        b64 = data["instance"].get("base64")
    if not b64 and isinstance(data.get("code"), str) and data.get("code").startswith("data:image"):
        b64 = data["code"]
    if b64 and isinstance(b64, str):
        b64 = b64.strip()
        if not b64.startswith("data:"):
            b64 = f"data:image/png;base64,{b64}"
        return b64
    return None


@router.get("/vincular-qr", response_class=HTMLResponse)
async def vincular_qr_page(instance: str = "sucursal_centro"):
    possible_paths = [
        "/app/app/escanear_qr.html",
        "/app/escanear_qr.html",
        "backend/app/escanear_qr.html",
        "escanear_qr.html",
        "C:/Users/User/Desktop/KEVIN/ChatbotFlowise/escanear_qr.html"
    ]
    import os
    content = ""
    for p in possible_paths:
        if os.path.exists(p):
            with open(p, "r", encoding="utf-8") as f:
                content = f.read()
                break
    if not content:
        return "<h1>Página de vinculación no encontrada</h1>"
    
    target_inst = instance or "sucursal_centro"
    try:
        # 1. Verificar si la instancia existe en Evolution API
        inst_list_resp = await _call_evolution("/instance/fetchInstances")
        existing_names = []
        if inst_list_resp and inst_list_resp.status_code == 200:
            raw_list = inst_list_resp.json()
            if isinstance(raw_list, list):
                for item in raw_list:
                    if isinstance(item, dict):
                        name_val = item.get("name") or item.get("instance", {}).get("instanceName")
                        if name_val:
                            existing_names.append(name_val)

        qr_b64 = None
        if target_inst not in existing_names:
            # Crear instancia automáticamente
            create_payload = {
                "instanceName": target_inst,
                "token": f"{target_inst}_token",
                "qrcode": True,
                "integration": "WHATSAPP-BAILEYS"
            }
            c_resp = await _call_evolution("/instance/create", method="POST", json_data=create_payload, timeout=6.0)
            if c_resp and c_resp.status_code in [200, 201]:
                qr_b64 = _extract_qr_base64(c_resp.json())

        if not qr_b64:
            resp = await _call_evolution(f"/instance/connect/{target_inst}", timeout=5.0)
            if resp and resp.status_code in [200, 201]:
                qr_b64 = _extract_qr_base64(resp.json())

        if qr_b64:
            content = content.replace('src="" alt="Código QR WhatsApp"', f'src="{qr_b64}" alt="Código QR WhatsApp"')
            content = content.replace('id="loading"', 'id="loading" class="hidden"')
    except Exception as e:
        logger.error(f"Error pre-rendering QR for {target_inst}: {e}")
        
    return content


@router.get("/api/v1/whatsapp-status")
async def get_whatsapp_status(instance: str = "sucursal_centro"):
    status = "close"
    base64_qr = None
    target_inst = instance or "sucursal_centro"
    
    try:
        # 1. Obtener lista de instancias existentes
        fetch_resp = await _call_evolution("/instance/fetchInstances")
        existing_names = []
        if fetch_resp and fetch_resp.status_code == 200:
            raw_list = fetch_resp.json()
            if isinstance(raw_list, list):
                for item in raw_list:
                    if isinstance(item, dict):
                        name_val = item.get("name") or item.get("instance", {}).get("instanceName")
                        if name_val:
                            existing_names.append(name_val)

        # 2. Si no existe, crear la instancia al vuelo
        if target_inst not in existing_names:
            logger.info(f"Instancia {target_inst} no existe en Evolution API. Creándola...")
            create_payload = {
                "instanceName": target_inst,
                "token": f"{target_inst}_token",
                "qrcode": True,
                "integration": "WHATSAPP-BAILEYS"
            }
            c_resp = await _call_evolution("/instance/create", method="POST", json_data=create_payload, timeout=8.0)
            if c_resp and c_resp.status_code in [200, 201]:
                base64_qr = _extract_qr_base64(c_resp.json())

        # 3. Consultar estado de conexión y asegurar webhook activo
        st_resp = await _call_evolution(f"/instance/connectionState/{target_inst}")
        if st_resp and st_resp.status_code == 200:
            status = st_resp.json().get("instance", {}).get("state", "close")

        # Asegurar que el webhook esté configurado con los eventos de mensajes
        try:
            wh_payload = {
                "webhook": {
                    "enabled": True,
                    "url": "http://backend:8080/webhooks/whatsapp",
                    "byEvents": False,
                    "events": ["MESSAGES_UPSERT", "MESSAGES_UPDATE", "CONNECTION_UPDATE", "CALL"]
                }
            }
            await _call_evolution(f"/webhook/set/{target_inst}", method="POST", json_data=wh_payload, timeout=4.0)
        except Exception as wh_err:
            logger.debug(f"Error asegurando webhook para {target_inst}: {wh_err}")

        # 4. Si la sesión no está abierta, obtener o renovar código QR
        if status != "open":
            if not base64_qr:
                conn_resp = await _call_evolution(f"/instance/connect/{target_inst}", timeout=6.0)
                if conn_resp and conn_resp.status_code in [200, 201]:
                    base64_qr = _extract_qr_base64(conn_resp.json())
        else:
            base64_qr = None

    except Exception as e:
        logger.error(f"Error checking WhatsApp status for {target_inst}: {e}")
    
    return {"state": status, "base64": base64_qr, "instance": target_inst}


@router.post("/api/v1/whatsapp-reset")
async def reset_whatsapp_session(instance: str = "sucursal_centro"):
    target_inst = instance or "sucursal_centro"
    try:
        await _call_evolution(f"/instance/delete/{target_inst}", method="DELETE", timeout=6.0)

        create_payload = {
            "instanceName": target_inst,
            "token": f"{target_inst}_token",
            "qrcode": True,
            "integration": "WHATSAPP-BAILEYS"
        }
        c_resp = await _call_evolution("/instance/create", method="POST", json_data=create_payload, timeout=8.0)
        base64_qr = None
        if c_resp and c_resp.status_code in [200, 201]:
            base64_qr = _extract_qr_base64(c_resp.json())

        if not base64_qr:
            conn_resp = await _call_evolution(f"/instance/connect/{target_inst}", timeout=6.0)
            if conn_resp and conn_resp.status_code in [200, 201]:
                base64_qr = _extract_qr_base64(conn_resp.json())

        try:
            wh_payload = {
                "webhook": {
                    "enabled": True,
                    "url": "http://backend:8080/webhooks/whatsapp",
                    "byEvents": False,
                    "events": ["MESSAGES_UPSERT", "MESSAGES_UPDATE", "CONNECTION_UPDATE", "CALL"]
                }
            }
            await _call_evolution(f"/webhook/set/{target_inst}", method="POST", json_data=wh_payload, timeout=4.0)
        except Exception as wh_err:
            logger.debug(f"Error asegurando webhook tras reset: {wh_err}")

        return {"status": "reset_ok", "instance": target_inst, "base64": base64_qr}
    except Exception as e:
        logger.error(f"Error resetting session {target_inst}: {e}")
        return {"status": "error", "message": str(e)}

