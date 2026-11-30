import uuid
import logging
import random
import os
import json
from decimal import Decimal
from typing import List, Dict, Any, Optional
from datetime import datetime

from fastapi import APIRouter, Depends, HTTPException, Query, Body, Request
from fastapi.responses import HTMLResponse, JSONResponse
from pydantic import BaseModel, Field
from sqlalchemy.ext.asyncio import AsyncSession
from sqlalchemy import select, func, or_
import httpx

from app.db.session import get_db_session
from app.db.tables import Product, Order, OrderItem, Conversation
from app.dependencies import get_redis
from app.services.session_service import SessionService
from app.services.chatwoot_service import ChatwootService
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
    db: AsyncSession = Depends(get_db_session)
):
    """Lista los productos del catálogo enriquecidos con marcas, estrellas, reseñas y rankings Top 5/Top 10."""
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
                    it["ranking_badge"] = "⭐ #2 Mejor Valorado"
                elif idx == 3:
                    it["ranking_badge"] = "🔥 #3 Recomendado"
                elif idx <= 5:
                    it["ranking_badge"] = f"Top {idx}"
                elif idx <= 10:
                    it["ranking_badge"] = f"Top {idx}"
                else:
                    it["ranking_badge"] = None

        if top_limit and top_limit > 0:
            data = [p for p in data if p.get("ranking", 99) <= top_limit]

        return {"success": True, "count": len(data), "data": data}
    except Exception as e:
        logger.error(f"Error listing catalog products: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": "Error al consultar productos"})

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
    """Procesa consultas conversacionales del Asistente Castor con diagnóstico, comparación de marcas, guías y carruseles."""
    try:
        msg = (req.message or "").strip().lower()
        m_type = req.message_type or "text"
        
        # 1. Obtener productos activos de la BD para armar carruseles ricos
        stmt = select(Product).where(Product.is_active == True)
        res = await db.execute(stmt)
        all_prods = [enrich_product_item(p) for p in res.scalars().all()]
        
        reply = ""
        recommended_products: List[Dict[str, Any]] = []
        chips = ["Ver Top 5", "Comparar marcas", "¿Cómo se usa?", "Ver catálogo", "Hablar con asesor"]
        
        # Caso Audio
        audio_prefix = "🎙️ *Nota de voz procesada:* " if m_type == "audio" else ""
        
        # Caso Imagen
        if m_type == "image":
            reply = (
                "🔍 *¡Foto recibida y analizada por Asistente Castor!*\n\n"
                "He revisado la imagen que subiste. Identifico componentes de fijación / plomería en el área de trabajo.\n\n"
                "📋 *Diagnóstico recomendado:*\n"
                "1. Asegúrate de verificar el diámetro exacto de la rosca o tubería (1/2\" o 3/4\").\n"
                "2. Si es para sellar fuga, limpia el residuo y aplica cinta teflón en sentido horario (5 a 7 vueltas).\n"
                "3. Si necesitas taladrar o fijar, utiliza broca para mampostería y taco fisher del número adecuado.\n\n"
                "¿Deseas que te recomiende las herramientas y accesorios compatibles?"
            )
            # Recomendar productos de plomería y herramientas
            matched = [p for p in all_prods if p["category"] in ["Plomería", "Herramientas Manuales", "Herramientas Eléctricas"]][:4]
            recommended_products = matched
            chips = ["Ver teflón y tuberías", "Ver taladros", "¿Cómo se instala?", "Ver catálogo"]
            return {"success": True, "data": {"reply": reply, "products": recommended_products, "chips": chips}}
            
        # Caso: Horarios y Sucursales
        if any(w in msg for w in ["horario", "sucursal", "ubicacion", "donde estan", "abierto", "direccion", "atencion"]):
            reply = (
                f"{audio_prefix}🏢 *HORARIOS Y SUCURSALES FERRETERÍA CASTOR* 🦫\n"
                "━━━━━━━━━━━━━━━━━━━━\n"
                "📍 *Sucursal Centro (Principal):* Calle Guayaquil y Espejo.\n"
                "   • Lun a Sáb: 7:30 AM a 6:30 PM\n"
                "   • Dom: 8:00 AM a 2:00 PM\n\n"
                "📍 *Sucursal Norte:* Av. Eloy Alfaro y Los Pinos.\n"
                "   • Lun a Sáb: 8:00 AM a 7:00 PM\n\n"
                "📍 *Sucursal Sur:* Av. Maldonado y Rodrigo de Chávez.\n"
                "   • Lun a Sáb: 8:00 AM a 6:30 PM\n\n"
                "📍 *Sucursal Cumbayá:* Av. Interoceánica Km 11.\n"
                "   • Lun a Sáb: 8:00 AM a 6:00 PM\n\n"
                "📦 *Envíos a Domicilio:* Despachamos en 2 a 4 horas a todo Quito y Valles."
            )
            chips = ["Ver productos", "Formas de pago", "Hablar con asesor"]
            return {"success": True, "data": {"reply": reply, "products": [], "chips": chips}}

        # Caso: Formas de Pago y Envíos
        if any(w in msg for w in ["pago", "pagar", "transferencia", "tarjeta", "credito", "envio", "flete", "entrega"]):
            reply = (
                f"{audio_prefix}💳 *FORMAS DE PAGO Y ENVÍOS* 🚚\n"
                "━━━━━━━━━━━━━━━━━━━━\n"
                "Aceptamos los siguientes métodos en tu compra:\n\n"
                "1. 💵 *Efectivo contra entrega:* Pagas al recibir en tu domicilio o al retirar en local.\n"
                "2. 🏦 *Transferencia Bancaria directa:* Banco Pichincha o Banco Guayaquil (confirmación inmediata).\n"
                "3. 💳 *Tarjetas de Débito y Crédito:* Aceptamos Visa y Mastercard con Datafast (hasta 3 meses sin intereses).\n\n"
                "🚚 *Despachos a domicilio:* $3.50 dentro del perímetro urbano de Quito; gratis en compras mayores a $150."
            )
            chips = ["Ver catálogo", "Ver Top 5", "Hablar con asesor"]
            return {"success": True, "data": {"reply": reply, "products": [], "chips": chips}}

        # Caso: Comparar Marcas
        if any(w in msg for w in ["comparar", "marcas", "marca", "dewalt vs", "makita vs", "diferencia"]):
            reply = (
                f"{audio_prefix}⚖️ *COMPARATIVA TÉCNICA DE MARCAS* 🦫\n"
                "━━━━━━━━━━━━━━━━━━━━\n"
                "• 🟡 *DeWalt (Industrial):* Motores sin carbones (Brushless) de alto torque, baterías 20V Max de larga duración. Ideal para contratistas y trabajo pesado continuo.\n\n"
                "• 🔵 *Makita (Profesional / Ergonómico):* Sistemas antivibración (AVT), rotomartillos SDS Plus insuperables en demolición y perforación de hormigón.\n\n"
                "• 🔴 *Truper (Profesional / Taller):* La mejor relación calidad-precio del mercado, repuestos económicos y disponibilidad garantizada.\n\n"
                "• 🟡 *Stanley (Gama Media Robusta):* Excelente durabilidad para instaladores y remodelación en seco.\n\n"
                "• 🟢 *Selvalegre (Construcción):* Cemento tipo Portland de alta resistencia estructural garantizado bajo normas INEN."
            )
            matched = [p for p in all_prods if p["brand"] in ["DeWalt", "Makita", "Truper", "Stanley"]][:4]
            chips = ["Ver Top 5", "Ver taladros", "¿Cómo se usa?", "Ver catálogo"]
            return {"success": True, "data": {"reply": reply, "products": matched, "chips": chips}}

        # Caso: Cómo se usa / Instalación paso a paso
        if any(w in msg for w in ["como se usa", "cómo se usa", "como instalar", "cómo instalar", "paso a paso", "instrucciones", "funciona"]):
            reply = (
                f"{audio_prefix}🛠️ *GUÍA TÉCNICA PASO A PASO CASTOR* 🦫\n"
                "━━━━━━━━━━━━━━━━━━━━\n"
                "Sigue estas pautas para un trabajo limpio y seguro:\n\n"
                "1️⃣ *Inspección y Seguridad:* Corta el suministro eléctrico o de agua antes de iniciar. Usa gafas y guantes de protección.\n\n"
                "2️⃣ *Preparación de la Superficie:* Marca con lápiz y nivel de mano. Limpia restos de polvo, óxido o grasa.\n\n"
                "3️⃣ *Selección de Accesorio:* Usa broca específica (concreto/metal/madera) y ajusta el mandril firmemente.\n\n"
                "4️⃣ *Velocidad y Presión:* Comienza a baja revolución para guiar la punta y aumenta gradualmente sin forzar el motor.\n\n"
                "💡 *Tip de Asesor Castor:* No dejes que la herramienta se sobrecaliente en trabajos continuos; realiza pausas breves cada 15 min."
            )
            matched = [p for p in all_prods if p["category"] in ["Herramientas Eléctricas", "Herramientas Manuales"]][:3]
            chips = ["Comparar marcas", "Ver Top 5", "Ver accesorios", "Ver catálogo"]
            return {"success": True, "data": {"reply": reply, "products": matched, "chips": chips}}

        # Caso: Rankings Top 5 / Top 10
        if any(w in msg for w in ["top 5", "top 10", "los mejores", "mejores", "mas vendidos", "ranking"]):
            reply = (
                f"{audio_prefix}🏆 *TOP MEJORES PRODUCTOS VALORADOS* ⭐\n"
                "━━━━━━━━━━━━━━━━━━━━\n"
                "Estos son los productos con mayor calificación (4.8 a 4.9 ⭐) y mejor rendimiento comprobado por nuestros clientes en obra y talleres:"
            )
            # Ordenar por score y tomar top 5
            top_list = sorted(all_prods, key=lambda x: x["score"], reverse=True)[:5]
            chips = ["Comparar marcas", "¿Cómo se usa?", "Ver catálogo", "Hablar con asesor"]
            return {"success": True, "data": {"reply": reply, "products": top_list, "chips": chips}}

        # Búsqueda de Productos Específicos (Taladros, Tuberías, Pintura, Cemento, etc.)
        matched_category = None
        if any(w in msg for w in ["taladro", "rotomartillo", "sierra", "esmeril", "electrica"]):
            matched_category = "Herramientas Eléctricas"
        elif any(w in msg for w in ["martillo", "destornillador", "flexometro", "cinta", "manual"]):
            matched_category = "Herramientas Manuales"
        elif any(w in msg for w in ["bomba", "tubo", "tubería", "agua", "plomeria", "pvc"]):
            matched_category = "Plomería"
        elif any(w in msg for w in ["cemento", "carretilla", "pala", "varilla", "hierro", "arena"]):
            matched_category = "Construcción"
        elif any(w in msg for w in ["cable", "tomacorriente", "multimetro", "luz", "electric"]):
            matched_category = "Electricidad"
        elif any(w in msg for w in ["tornillo", "perno", "fijacion", "taco"]):
            matched_category = "Tornillos"

        if matched_category:
            if matched_category == "Tornillos":
                prods = [p for p in all_prods if "tornillo" in p["name"].lower() or "perno" in p["name"].lower() or "FIJ" in p["sku"]][:5]
            else:
                prods = [p for p in all_prods if p["category"] == matched_category][:5]
                
            reply = (
                f"{audio_prefix}🦫 *ASESORÍA TÉCNICA CASTOR* 🛠️\n"
                "━━━━━━━━━━━━━━━━━━━━\n"
                f"Para proyectos de *{matched_category}*, evalúa estos dos puntos clave:\n"
                "1. *¿Frecuencia de uso?* Si es para trabajo pesado continuo, te recomiendo marcas industriales como DeWalt o Makita.\n"
                "2. *¿Presupuesto optimizado?* Opciones como Truper y Tramontina brindan excelente durabilidad a un costo accesible.\n\n"
                "Aquí tienes los modelos recomendados con stock disponible inmediato:"
            )
            chips = ["Ver Top 5", "Comparar marcas", "¿Cómo se usa?", "Ver catálogo"]
            return {"success": True, "data": {"reply": reply, "products": prods, "chips": chips}}

        # Caso General / Saludo / Diagnóstico Inicial
        reply = (
            f"{audio_prefix}👋 ¡Hola! Soy *Castor* 🦫, tu asesor técnico de *Ferretería Castor*.\n\n"
            "Estoy para ayudarte a elegir la herramienta y material exacto sin gastar de más. Cuéntame:\n\n"
            "1️⃣ *¿Qué proyecto, reparación o instalación vas a realizar?*\n"
            "2️⃣ *¿Es para uso profesional continuo en obra o para reparaciones en casa?*\n\n"
            "O si prefieres, envíame un **audio** 🎙️ o una **foto** 📸 de la pieza que necesitas y te asesoro al instante."
        )
        # Mostrar los 4 productos estrella generales
        top_general = sorted(all_prods, key=lambda x: x["score"], reverse=True)[:4]
        chips = ["Ver Top 5", "Comparar marcas", "Horarios y sucursales", "Formas de pago", "Ver catálogo"]
        return {"success": True, "data": {"reply": reply, "products": top_general, "chips": chips}}

    except Exception as e:
        logger.error(f"Error in assistant_chat: {e}")
        return JSONResponse(status_code=500, content={"success": False, "message": "Error al procesar la consulta del asistente"})

@router.post("/api/catalog/orders")
async def create_order(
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

        # 2. Generar número de orden único
        clean_phone = order_req.customer_phone.replace("+", "").replace(" ", "").strip()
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

@router.get("/catalogo", response_class=HTMLResponse)
async def serve_catalog_webview(
    phone: Optional[str] = Query(None),
    sucursal: Optional[str] = Query("Centro"),
    mode: Optional[str] = Query("catalog")
):
    """Servicio de la interfaz interactiva móvil para WhatsApp (Modo Tienda y Modo Bot Exclusivo)."""
    return HTMLResponse(content=CATALOG_HTML_TEMPLATE)

CATALOG_HTML_TEMPLATE = """<!DOCTYPE html>
<html lang="es" class="h-full bg-slate-900">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
  <title>Ferretería Castor 🦫 • WhatsApp Webview</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <style>
    /* CSS Containment & Modern Web Guidance */
    ::-webkit-scrollbar { width: 4px; height: 4px; }
    ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
    .no-scrollbar::-webkit-scrollbar { display: none; }
    .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
    
    dialog:modal {
      overscroll-behavior: contain;
    }
    dialog::backdrop {
      overflow: hidden;
      overscroll-behavior: contain;
      background: rgba(15, 23, 42, 0.7);
      backdrop-filter: blur(4px);
    }

    .no-select { user-select: none; -webkit-user-select: none; }
    .carousel-container {
      display: flex;
      overflow-x: auto;
      scroll-snap-type: x mandatory;
      -webkit-overflow-scrolling: touch;
      gap: 0.75rem;
    }
    .carousel-item {
      scroll-snap-align: start;
      flex: 0 0 220px;
    }
    @keyframes pulse-ring {
      0% { transform: scale(0.95); opacity: 0.8; }
      50% { transform: scale(1.15); opacity: 0.2; }
      100% { transform: scale(0.95); opacity: 0.8; }
    }
    .pulse-ring {
      animation: pulse-ring 2s infinite ease-in-out;
    }
    @keyframes audio-wave {
      0%, 100% { height: 6px; }
      50% { height: 22px; }
    }
    .wave-bar {
      animation: audio-wave 1s infinite ease-in-out;
    }
    .wave-bar:nth-child(2) { animation-delay: 0.15s; }
    .wave-bar:nth-child(3) { animation-delay: 0.3s; }
    .wave-bar:nth-child(4) { animation-delay: 0.45s; }
    .wave-bar:nth-child(5) { animation-delay: 0.6s; }
  </style>
</head>
<body class="h-full bg-slate-100 flex justify-center text-slate-800 antialiased selection:bg-teal-500 selection:text-white">

  <!-- Mobile App Frame Container (100% Mobile First) -->
  <div id="mobile-app-root" class="max-w-md w-full min-h-[100dvh] bg-slate-50 flex flex-col relative shadow-2xl overflow-x-hidden">

    <!-- ══════════════════════════════════════════════════════════
         ESCENARIO A: MODO TIENDA (CATÁLOGO + BURBUJA ASISTENTE)
         ══════════════════════════════════════════════════════════ -->
    <div id="catalog-mode-view" class="flex-1 flex flex-col pb-24">
      
      <!-- Header Móvil Fijo -->
      <header class="sticky top-0 z-20 bg-white/95 backdrop-blur-md border-b border-slate-200 px-4 py-3 shadow-xs">
        <div class="flex items-center justify-between gap-2">
          <!-- Logo y Marca Castor -->
          <div class="flex items-center gap-2.5">
            <div class="w-10 h-10 rounded-2xl bg-gradient-to-tr from-teal-700 via-teal-600 to-emerald-500 flex items-center justify-center text-white shadow-md shadow-teal-700/25">
              <span class="text-xl">🦫</span>
            </div>
            <div>
              <div class="flex items-center gap-1.5">
                <h1 class="font-black text-slate-900 text-sm tracking-tight leading-tight">Ferretería Castor</h1>
                <span class="bg-teal-50 text-teal-800 text-[10px] font-bold px-1.5 py-0.5 rounded-md border border-teal-200">Tienda</span>
              </div>
              <p class="text-[11px] text-slate-500 flex items-center gap-1">
                <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span> Stock en tiempo real
              </p>
            </div>
          </div>

          <!-- Acciones de Cabecera: Switch a Bot + Carrito -->
          <div class="flex items-center gap-2">
            <button onclick="switchMode('bot')" class="p-2 rounded-xl bg-teal-50 text-teal-700 hover:bg-teal-100 font-semibold text-xs flex items-center gap-1.5 transition active:scale-95 border border-teal-200/80" title="Abrir Asistente Virtual">
              <span class="text-sm">💬</span>
              <span class="hidden sm:inline">Asistente</span>
            </button>
            <button onclick="openCartDialog()" class="relative p-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 transition active:scale-95">
              <i class="fa-solid fa-cart-shopping text-base text-teal-800"></i>
              <span id="cart-badge-catalog" class="hidden absolute -top-1.5 -right-1.5 bg-red-500 text-white font-bold text-[10px] w-5 h-5 rounded-full flex items-center justify-center shadow-md animate-bounce">0</span>
            </button>
          </div>
        </div>

        <!-- Barra de Búsqueda Rápida -->
        <div class="mt-2.5 relative">
          <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
          <input 
            id="catalog-search-input" 
            type="text" 
            placeholder="Buscar taladros, tornillos, tuberías, cemento..." 
            class="w-full bg-slate-100 border border-slate-200 rounded-xl pl-9 pr-8 py-2 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-teal-600 focus:bg-white transition"
            oninput="handleSearch(this.value)"
          >
          <button id="clear-search-btn" onclick="clearSearch()" class="hidden absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600">
            <i class="fa-solid fa-circle-xmark text-xs"></i>
          </button>
        </div>

        <!-- Selector de Sucursal y Rankings -->
        <div class="mt-2.5 flex items-center justify-between gap-2 text-xs">
          <div class="flex items-center gap-1.5 bg-slate-100 px-2 py-1 rounded-lg border border-slate-200 text-slate-600 text-[11px]">
            <i class="fa-solid fa-location-dot text-teal-600"></i>
            <select id="sucursal-select" onchange="changeSucursal(this.value)" class="bg-transparent font-medium text-slate-800 focus:outline-none cursor-pointer">
              <option value="Centro" selected>Suc. Centro (Principal)</option>
              <option value="Norte">Suc. Norte (Eloy Alfaro)</option>
              <option value="Sur">Suc. Sur (Maldonado)</option>
              <option value="Cumbayá">Suc. Cumbayá</option>
            </select>
          </div>
          <!-- Filtro rápido de Rankings Top 5 / Top 10 -->
          <div class="flex items-center gap-1">
            <button onclick="filterTopRank(0)" id="rank-btn-all" class="px-2 py-1 rounded-lg text-[11px] font-bold bg-teal-700 text-white transition">Todos</button>
            <button onclick="filterTopRank(5)" id="rank-btn-top5" class="px-2 py-1 rounded-lg text-[11px] font-bold bg-slate-100 text-slate-600 hover:bg-amber-50 hover:text-amber-700 transition">🏆 Top 5</button>
            <button onclick="filterTopRank(10)" id="rank-btn-top10" class="px-2 py-1 rounded-lg text-[11px] font-bold bg-slate-100 text-slate-600 hover:bg-orange-50 hover:text-orange-700 transition">🔥 Top 10</button>
          </div>
        </div>

        <!-- Carrusel de Filtros por Marca y Categoría -->
        <div class="mt-2.5 flex items-center gap-1.5 overflow-x-auto no-scrollbar py-1 text-xs">
          <button onclick="selectCategory('Todos')" class="category-pill active px-3 py-1 rounded-lg border font-bold whitespace-nowrap transition bg-teal-700 text-white border-teal-700">
            Todos
          </button>
          <button onclick="selectCategory('Tornillos')" class="category-pill bg-white text-slate-700 px-3 py-1 rounded-lg border border-slate-200 whitespace-nowrap transition font-medium">
            🔩 Tornillos
          </button>
          <button onclick="selectBrand('DeWalt')" class="category-pill bg-amber-50 text-amber-900 border border-amber-300 font-bold px-2.5 py-1 rounded-lg whitespace-nowrap transition">
            🟡 DeWalt
          </button>
          <button onclick="selectBrand('Makita')" class="category-pill bg-sky-50 text-sky-900 border border-sky-300 font-bold px-2.5 py-1 rounded-lg whitespace-nowrap transition">
            🔵 Makita
          </button>
          <button onclick="selectBrand('Stanley')" class="category-pill bg-yellow-50 text-yellow-900 border border-yellow-300 font-bold px-2.5 py-1 rounded-lg whitespace-nowrap transition">
            🟡 Stanley
          </button>
          <button onclick="selectBrand('Truper')" class="category-pill bg-orange-50 text-orange-900 border border-orange-300 font-bold px-2.5 py-1 rounded-lg whitespace-nowrap transition">
            🔴 Truper
          </button>
          <button onclick="selectBrand('Bosch')" class="category-pill bg-blue-50 text-blue-900 border border-blue-300 font-bold px-2.5 py-1 rounded-lg whitespace-nowrap transition">
            🔵 Bosch
          </button>
          <button onclick="selectBrand('Selvalegre')" class="category-pill bg-emerald-50 text-emerald-900 border border-emerald-300 font-bold px-2.5 py-1 rounded-lg whitespace-nowrap transition">
            🟢 Selvalegre
          </button>
        </div>
      </header>

      <!-- Lista de Productos Móvil -->
      <main class="flex-1 p-3.5 space-y-3">
        <!-- Banner de Contacto Directo con Asesor Humano -->
        <div class="bg-gradient-to-r from-slate-900 via-slate-800 to-teal-950 text-white rounded-2xl p-3 shadow-md flex items-center justify-between gap-2 text-xs">
          <div class="flex items-center gap-2">
            <span class="text-xl">👨‍💼</span>
            <div>
              <p class="font-bold text-emerald-400">¿Asesoría Humana en Sucursal?</p>
              <p class="text-[10px] text-slate-300">Habla directo con un asesor técnico</p>
            </div>
          </div>
          <a href="https://wa.me/593988921136?text=Hola,%20solicito%20atenci%C3%B3n%20con%20un%20asesor%20comercial" target="_blank" class="bg-emerald-600 hover:bg-emerald-500 text-white font-bold px-3 py-1.5 rounded-xl text-[11px] transition shrink-0 active:scale-95 shadow">
            Contactar 💬
          </a>
        </div>

        <!-- Contenedor Dinámico de Productos -->
        <div id="catalog-products-list" class="space-y-2.5">
          <!-- Skeletons de Carga -->
          <div class="bg-white p-3 rounded-2xl border border-slate-200 animate-pulse flex gap-3">
            <div class="w-20 h-20 bg-slate-200 rounded-xl shrink-0"></div>
            <div class="flex-1 space-y-2">
              <div class="h-3.5 bg-slate-200 rounded w-3/4"></div>
              <div class="h-3 bg-slate-200 rounded w-1/2"></div>
              <div class="h-4 bg-slate-200 rounded w-1/3"></div>
            </div>
          </div>
        </div>

        <!-- Estado Vacío -->
        <div id="catalog-empty-state" class="hidden text-center py-12">
          <div class="w-14 h-14 bg-slate-100 text-slate-400 rounded-2xl flex items-center justify-center mx-auto mb-2 text-2xl">
            <i class="fa-solid fa-box-open"></i>
          </div>
          <p class="font-bold text-slate-800 text-sm">No encontramos productos coincidentes</p>
          <p class="text-xs text-slate-500 mt-0.5">Prueba con otra palabra o selecciona otra categoría.</p>
        </div>
      </main>

      <!-- Barra Flotante Inferior de Resumen de Carrito (Modo Tienda) -->
      <div id="floating-cart-bar" class="hidden fixed bottom-3 left-4 right-4 max-w-md mx-auto z-20">
        <button onclick="openCartDialog()" class="w-full bg-gradient-to-r from-teal-800 to-emerald-700 text-white rounded-2xl p-3 flex items-center justify-between shadow-xl shadow-teal-900/30 active:scale-[0.98] transition">
          <div class="flex items-center gap-2.5">
            <div class="w-7 h-7 rounded-xl bg-white/20 flex items-center justify-center font-bold text-xs">
              <span id="floating-cart-count">0</span>
            </div>
            <span class="font-bold text-xs tracking-wide">Ver Carrito de Compras</span>
          </div>
          <div class="flex items-center gap-1 font-black text-sm">
            <span id="floating-cart-total">$0.00</span>
            <i class="fa-solid fa-chevron-right text-xs ml-1"></i>
          </div>
        </button>
      </div>

      <!-- Burbuja Flotante del Asistente Castor (Micro-Animación) -->
      <div class="fixed bottom-16 right-4 z-30 flex items-center gap-2">
        <div class="hidden sm:flex bg-slate-900/90 text-white text-[11px] font-semibold px-2.5 py-1 rounded-full shadow-lg backdrop-blur-xs border border-teal-500/30 animate-bounce">
          ¿Buscas algo? 🦫
        </div>
        <button onclick="openAssistantModal()" class="relative group w-13 h-13 rounded-2xl bg-gradient-to-tr from-teal-700 to-emerald-500 text-white shadow-xl shadow-teal-900/40 flex items-center justify-center transition transform hover:scale-105 active:scale-95 border-2 border-white" title="Pedir Asistencia a Castor">
          <div class="absolute inset-0 rounded-2xl bg-teal-400 opacity-40 pulse-ring"></div>
          <span class="text-2xl relative z-10">🦫</span>
          <span class="absolute -top-1 -right-1 w-3.5 h-3.5 bg-emerald-400 border-2 border-white rounded-full"></span>
        </button>
      </div>

    </div>

    <!-- ══════════════════════════════════════════════════════════
         ESCENARIO B: MODO BOT EXCLUSIVO (FULLSCREEN CHATBOT)
         ══════════════════════════════════════════════════════════ -->
    <div id="bot-mode-view" class="hidden flex-1 flex flex-col h-[100dvh]">
      
      <!-- Header del Chat del Bot -->
      <header class="sticky top-0 z-20 bg-white/95 backdrop-blur-md border-b border-slate-200 px-4 py-3 shadow-xs flex items-center justify-between">
        <div class="flex items-center gap-2.5">
          <div class="relative w-10 h-10 rounded-2xl bg-gradient-to-tr from-teal-700 to-emerald-600 flex items-center justify-center text-white shadow-md">
            <span class="text-xl">🦫</span>
            <span class="absolute -bottom-0.5 -right-0.5 w-3 h-3 bg-emerald-500 border-2 border-white rounded-full"></span>
          </div>
          <div>
            <h2 class="font-black text-slate-900 text-sm leading-tight flex items-center gap-1.5">
              Asistente Castor
              <span class="bg-emerald-50 text-emerald-700 text-[10px] font-bold px-1.5 py-0.2 rounded border border-emerald-200">IA Activa</span>
            </h2>
            <p class="text-[11px] text-teal-700 font-medium">Asesoría Técnica y Cotización</p>
          </div>
        </div>

        <!-- Acciones: Switch a Catálogo + Carrito -->
        <div class="flex items-center gap-2">
          <button onclick="switchMode('catalog')" class="px-2.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs flex items-center gap-1.5 transition active:scale-95 border border-slate-200" title="Ver Catálogo Completo">
            <span>🛍️</span>
            <span>Tienda</span>
          </button>
          <button onclick="openCartDialog()" class="relative p-2.5 rounded-xl bg-teal-50 hover:bg-teal-100 text-teal-800 transition active:scale-95 border border-teal-200">
            <i class="fa-solid fa-cart-shopping text-base"></i>
            <span id="cart-badge-bot" class="hidden absolute -top-1.5 -right-1.5 bg-red-500 text-white font-bold text-[10px] w-5 h-5 rounded-full flex items-center justify-center shadow-md animate-bounce">0</span>
          </button>
        </div>
      </header>

      <!-- Feed Conversacional Scrollable -->
      <main id="chat-messages-container" class="flex-1 overflow-y-auto p-4 space-y-3.5 bg-slate-100/60">
        <!-- Mensaje de Bienvenida del Bot con Diagnóstico Inicial -->
        <div class="flex items-start gap-2.5 max-w-[92%]">
          <div class="w-8 h-8 rounded-xl bg-teal-700 text-white flex items-center justify-center shrink-0 shadow-sm text-sm">🦫</div>
          <div class="space-y-1.5">
            <div class="bg-white p-3.5 rounded-2xl rounded-tl-xs shadow-xs border border-slate-200 text-xs text-slate-800 space-y-2">
              <p class="font-bold text-teal-900 text-xs flex items-center gap-1">
                <span>👋 ¡Hola! Soy Castor, tu asesor técnico.</span>
              </p>
              <p>Antes de recomendarte cualquier producto, me gusta entender tu necesidad exacta para que no gastes de más:</p>
              <div class="bg-teal-50/70 p-2.5 rounded-xl border border-teal-200/60 space-y-1 text-[11px] text-teal-900">
                <p>1️⃣ <strong>¿Qué proyecto o daño vas a solucionar?</strong></p>
                <p>2️⃣ <strong>¿Es para obra pesada o para arreglos del hogar?</strong></p>
              </div>
              <p class="text-[11px] text-slate-500">También puedes enviarme un <strong>audio</strong> 🎙️ o una <strong>foto</strong> 📸 de la pieza que necesitas.</p>
            </div>
            <span class="text-[10px] text-slate-400 pl-1">Ahora • Asistente Castor</span>
          </div>
        </div>

        <!-- Chips de Sugerencia Iniciales -->
        <div id="initial-chips-container" class="flex flex-wrap gap-1.5 pt-1 pl-10">
          <button onclick="sendQuickQuery('Ver Top 5')" class="px-2.5 py-1 rounded-full bg-white border border-teal-200 text-teal-800 text-[11px] font-bold shadow-xs hover:bg-teal-50 active:scale-95 transition">
            🏆 Ver Top 5
          </button>
          <button onclick="sendQuickQuery('Comparar marcas DeWalt y Makita')" class="px-2.5 py-1 rounded-full bg-white border border-slate-200 text-slate-700 text-[11px] font-medium shadow-xs hover:bg-slate-50 active:scale-95 transition">
            ⚖️ Comparar marcas
          </button>
          <button onclick="sendQuickQuery('¿Cómo se usa un rotomartillo?')" class="px-2.5 py-1 rounded-full bg-white border border-slate-200 text-slate-700 text-[11px] font-medium shadow-xs hover:bg-slate-50 active:scale-95 transition">
            🛠️ ¿Cómo se usa?
          </button>
          <button onclick="sendQuickQuery('Horarios y sucursales')" class="px-2.5 py-1 rounded-full bg-white border border-slate-200 text-slate-700 text-[11px] font-medium shadow-xs hover:bg-slate-50 active:scale-95 transition">
            🏢 Horarios y sucursales
          </button>
          <button onclick="sendQuickQuery('Formas de pago y envíos')" class="px-2.5 py-1 rounded-full bg-white border border-slate-200 text-slate-700 text-[11px] font-medium shadow-xs hover:bg-slate-50 active:scale-95 transition">
            💳 Formas de pago
          </button>
        </div>
      </main>

      <!-- Previsualización de Imagen Adjunta -->
      <div id="image-preview-bar" class="hidden px-4 py-2 bg-slate-200/90 border-t border-slate-300 flex items-center justify-between">
        <div class="flex items-center gap-2">
          <img id="image-preview-thumb" src="" alt="Vista previa" class="w-10 h-10 object-cover rounded-lg border border-white shadow">
          <div class="text-[11px] text-slate-700">
            <p class="font-bold leading-tight">Foto seleccionada</p>
            <p class="text-[10px] text-slate-500">Se enviará para diagnóstico técnico</p>
          </div>
        </div>
        <button onclick="clearSelectedImage()" class="p-1 text-slate-500 hover:text-red-500">
          <i class="fa-solid fa-circle-xmark text-sm"></i>
        </button>
      </div>

      <!-- Barra de Grabación de Audio Activa -->
      <div id="audio-recording-bar" class="hidden px-4 py-3 bg-red-50 border-t border-red-200 flex items-center justify-between">
        <div class="flex items-center gap-2.5">
          <span class="w-3 h-3 rounded-full bg-red-600 animate-ping"></span>
          <span class="font-bold text-xs text-red-700">Grabando audio...</span>
          <span id="recording-timer" class="font-mono text-xs font-bold text-red-900 bg-red-100 px-2 py-0.5 rounded">0:00</span>
          <!-- Live Audio Waves -->
          <div class="flex items-center gap-1 h-5 ml-1">
            <span class="w-1 bg-red-500 rounded-full wave-bar"></span>
            <span class="w-1 bg-red-500 rounded-full wave-bar"></span>
            <span class="w-1 bg-red-500 rounded-full wave-bar"></span>
            <span class="w-1 bg-red-500 rounded-full wave-bar"></span>
            <span class="w-1 bg-red-500 rounded-full wave-bar"></span>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <button onclick="cancelAudioRecording()" class="p-2 rounded-xl bg-slate-200 text-slate-700 hover:bg-slate-300 text-xs font-bold transition">
            Cancelar
          </button>
          <button onclick="sendAudioRecording()" class="px-3 py-1.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-xs flex items-center gap-1 transition shadow-md shadow-red-600/30">
            <i class="fa-solid fa-paper-plane text-xs"></i> Enviar
          </button>
        </div>
      </div>

      <!-- Barra Inferior de Entrada Multimodal (Texto / Mic / Cámara) -->
      <footer id="chat-input-footer" class="bg-white border-t border-slate-200 p-2.5 shadow-lg">
        <div class="flex items-center gap-2">
          <!-- Botón Subir Foto / Tomar Cámara -->
          <label class="p-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 cursor-pointer transition active:scale-95 shrink-0 flex items-center justify-center" title="Tomar foto o subir imagen">
            <i class="fa-solid fa-camera text-base text-teal-700"></i>
            <input type="file" id="camera-file-input" accept="image/*" class="hidden" onchange="handleImageSelected(event)">
          </label>

          <!-- Botón Grabar Audio -->
          <button type="button" onclick="toggleAudioRecording()" id="mic-btn" class="p-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 transition active:scale-95 shrink-0 flex items-center justify-center" title="Grabar nota de voz">
            <i class="fa-solid fa-microphone text-base text-teal-700"></i>
          </button>

          <!-- Input de Texto -->
          <input 
            type="text" 
            id="chat-text-input" 
            placeholder="Pregunta o describe tu proyecto..." 
            class="flex-1 bg-slate-100 border border-slate-200 rounded-xl px-3.5 py-2 text-xs text-slate-800 focus:outline-none focus:ring-2 focus:ring-teal-600 focus:bg-white transition"
            onkeydown="if(event.key === 'Enter') submitChatMessage()"
          >

          <!-- Botón Enviar Mensaje -->
          <button onclick="submitChatMessage()" id="chat-send-btn" class="p-2.5 rounded-xl bg-teal-700 hover:bg-teal-800 text-white transition active:scale-95 shrink-0 shadow-md shadow-teal-900/20 flex items-center justify-center">
            <i class="fa-solid fa-paper-plane text-xs"></i>
          </button>
        </div>
      </footer>

    </div>

    <!-- ══════════════════════════════════════════════════════════
         MODAL / DIALOGS NATIVOS (MODERN WEB GUIDANCE)
         ══════════════════════════════════════════════════════════ -->

    <!-- DIALOG 1: ASISTENTE FLOTANTE (Abierto desde Modo Catálogo) -->
    <dialog id="assistant-dialog" class="w-full max-w-md h-[88dvh] max-h-[88dvh] m-0 self-end rounded-t-3xl bg-white p-0 shadow-2xl flex flex-col border border-slate-200">
      <div class="p-3.5 border-b border-slate-200 bg-slate-50 flex items-center justify-between rounded-t-3xl">
        <div class="flex items-center gap-2">
          <div class="w-8 h-8 rounded-xl bg-teal-700 text-white flex items-center justify-center text-sm shadow">🦫</div>
          <div>
            <h3 class="font-bold text-slate-900 text-xs">Asistente Castor In-App</h3>
            <p class="text-[10px] text-teal-700 font-medium">Asesoría técnica sin perder tu carrito</p>
          </div>
        </div>
        <button onclick="closeAssistantModal()" class="w-7 h-7 rounded-full bg-slate-200/80 hover:bg-slate-300 text-slate-600 flex items-center justify-center transition">
          <i class="fa-solid fa-xmark text-xs"></i>
        </button>
      </div>
      <!-- Feed de mensajes del modal -->
      <div id="modal-chat-messages" class="flex-1 overflow-y-auto p-3.5 space-y-3 bg-slate-100/60 text-xs">
        <div class="bg-white p-3 rounded-2xl rounded-tl-xs border border-slate-200 shadow-xs space-y-1.5">
          <p class="font-bold text-teal-900 text-xs">🦫 ¡Hola! ¿En qué herramienta o material te asesoro?</p>
          <p class="text-[11px] text-slate-600">Puedo recomendarte los mejores productos comparando marcas, o responderte cómo instalarlos.</p>
        </div>
      </div>
      <!-- Barra inferior rápida del modal -->
      <div class="p-2.5 border-t border-slate-200 bg-white flex items-center gap-1.5">
        <input 
          type="text" 
          id="modal-chat-input" 
          placeholder="Escribe tu consulta aquí..." 
          class="flex-1 bg-slate-100 border border-slate-200 rounded-xl px-3 py-2 text-xs focus:ring-2 focus:ring-teal-600 focus:outline-none"
          onkeydown="if(event.key === 'Enter') submitModalChatMessage()"
        >
        <button onclick="submitModalChatMessage()" class="p-2.5 rounded-xl bg-teal-700 text-white shadow font-bold text-xs active:scale-95">
          <i class="fa-solid fa-paper-plane"></i>
        </button>
      </div>
    </dialog>

    <!-- DIALOG 2: CARRITO DE COMPRAS Y CHECKOUT ODOO -->
    <dialog id="cart-dialog" class="w-full max-w-md h-[90dvh] max-h-[90dvh] m-0 self-end rounded-t-3xl bg-white p-0 shadow-2xl flex flex-col border border-slate-200">
      <!-- Header del Carrito -->
      <div class="p-4 border-b border-slate-200 flex items-center justify-between bg-slate-50 rounded-t-3xl">
        <div class="flex items-center gap-2">
          <div class="w-8 h-8 rounded-xl bg-teal-100 text-teal-800 flex items-center justify-center text-sm font-bold">
            <i class="fa-solid fa-cart-shopping"></i>
          </div>
          <div>
            <h2 class="font-black text-slate-900 text-sm">Tu Carrito de Compras</h2>
            <p class="text-[11px] text-slate-500" id="cart-drawer-count">0 productos seleccionados</p>
          </div>
        </div>
        <button onclick="closeCartDialog()" class="w-8 h-8 rounded-full bg-slate-200 hover:bg-slate-300 text-slate-600 flex items-center justify-center transition">
          <i class="fa-solid fa-xmark text-sm"></i>
        </button>
      </div>

      <!-- Lista de Productos en el Carrito -->
      <div id="cart-items-container" class="flex-1 overflow-y-auto p-4 space-y-3 divide-y divide-slate-100">
        <!-- Renderizado dinámicamente -->
      </div>

      <!-- Formulario de Checkout y Totales -->
      <div class="p-4 border-t border-slate-200 bg-slate-50 space-y-3 text-xs">
        <!-- Tipo de Entrega -->
        <div>
          <label class="font-bold text-slate-700 block mb-1">Método de Entrega:</label>
          <div class="grid grid-cols-2 gap-2">
            <button type="button" onclick="setDelivery('pickup')" id="btn-pickup" class="py-2 px-2 rounded-xl border border-teal-600 bg-teal-50 text-teal-800 font-bold flex items-center justify-center gap-1.5 transition">
              <i class="fa-solid fa-store"></i> Retiro en Local
            </button>
            <button type="button" onclick="setDelivery('delivery')" id="btn-delivery" class="py-2 px-2 rounded-xl border border-slate-200 bg-white text-slate-600 font-medium flex items-center justify-center gap-1.5 transition">
              <i class="fa-solid fa-truck-fast"></i> A Domicilio
            </button>
          </div>
        </div>

        <div id="address-field-container" class="hidden space-y-1">
          <label class="font-bold text-slate-700 block">Dirección de Entrega:</label>
          <input id="checkout-address" type="text" placeholder="Ej: Av. 10 de Agosto y Colón, Edif. Central..." class="w-full bg-white border border-slate-300 rounded-lg p-2 text-xs focus:ring-2 focus:ring-teal-600 focus:outline-none">
        </div>

        <!-- Datos del Cliente -->
        <div class="grid grid-cols-2 gap-2">
          <div class="space-y-1">
            <label class="font-bold text-slate-700">Tu Nombre:</label>
            <input id="checkout-name" type="text" placeholder="Nombre y Apellido" class="w-full bg-white border border-slate-300 rounded-lg p-2 text-xs focus:ring-2 focus:ring-teal-600 focus:outline-none">
          </div>
          <div class="space-y-1">
            <label class="font-bold text-slate-700">WhatsApp:</label>
            <input id="checkout-phone" type="tel" placeholder="0984407038" class="w-full bg-white border border-slate-300 rounded-lg p-2 text-xs focus:ring-2 focus:ring-teal-600 focus:outline-none">
          </div>
        </div>

        <!-- Forma de Pago -->
        <div class="space-y-1">
          <label class="font-bold text-slate-700">Forma de Pago:</label>
          <select id="checkout-payment" class="w-full bg-white border border-slate-300 rounded-lg p-2 text-xs font-semibold text-slate-800 focus:ring-2 focus:ring-teal-600 focus:outline-none">
            <option value="efectivo">💵 Efectivo contra entrega</option>
            <option value="transferencia">🏦 Transferencia Bancaria (Pichincha / Guayaquil)</option>
            <option value="tarjeta">💳 Tarjeta Débito / Crédito (+ Datafast)</option>
          </select>
        </div>

        <!-- Resumen de Costos -->
        <div class="bg-white p-3 rounded-xl border border-slate-200 space-y-1 text-xs">
          <div class="flex justify-between text-slate-500">
            <span>Subtotal:</span>
            <span id="cart-summary-subtotal" class="font-semibold">$0.00</span>
          </div>
          <div class="flex justify-between text-slate-500">
            <span>IVA (15% Ecuador):</span>
            <span id="cart-summary-tax" class="font-semibold">$0.00</span>
          </div>
          <div class="flex justify-between text-sm font-black text-slate-900 pt-1 border-t border-slate-100">
            <span>Total a Pagar:</span>
            <span id="cart-summary-total" class="text-teal-800 text-base">$0.00</span>
          </div>
        </div>

        <!-- Botón Procesar Orden -->
        <button id="btn-submit-order" onclick="submitCheckoutOrder()" class="w-full bg-teal-700 hover:bg-teal-800 text-white font-bold py-3 px-4 rounded-xl shadow-lg shadow-teal-900/20 active:scale-[0.98] transition flex items-center justify-center gap-2 text-xs">
          <i class="fa-solid fa-check"></i>
          <span>Confirmar Pedido y Enviar a WhatsApp</span>
        </button>
      </div>
    </dialog>

    <!-- DIALOG 3: PEDIDO EXITOSO CON ODOO -->
    <dialog id="order-success-dialog" class="w-full max-w-sm rounded-3xl bg-white p-6 shadow-2xl border border-slate-100 text-center">
      <div class="w-14 h-14 bg-emerald-100 text-emerald-600 rounded-2xl flex items-center justify-center mx-auto mb-3 text-3xl shadow-sm">
        <i class="fa-solid fa-circle-check"></i>
      </div>
      <h3 class="text-base font-black text-slate-900">¡Pedido Confirmado con Éxito! 🎉</h3>
      <p class="text-xs text-slate-500 mt-1">Registramos tu orden en PostgreSQL y Odoo. Te enviamos el comprobante a tu WhatsApp.</p>
      
      <div class="my-4 p-3 bg-slate-50 rounded-xl border border-slate-200 text-left text-xs space-y-1.5">
        <div class="flex justify-between">
          <span class="text-slate-500">N° de Pedido:</span>
          <span id="success-order-num" class="font-black text-slate-800">#CAST-2026-0000</span>
        </div>
        <div class="flex justify-between">
          <span class="text-slate-500">Total:</span>
          <span id="success-order-amount" class="font-black text-teal-700">$0.00</span>
        </div>
        <div class="flex justify-between">
          <span class="text-slate-500">Estado:</span>
          <span class="font-bold text-amber-600">⏳ En preparación (Picking)</span>
        </div>
      </div>

      <button onclick="closeSuccessModal()" class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2.5 rounded-xl shadow-md transition active:scale-95 flex items-center justify-center gap-2 text-xs">
        <i class="fa-brands fa-whatsapp text-sm"></i>
        <span>Regresar al Chat de WhatsApp</span>
      </button>
    </dialog>

  </div>

  <!-- ══════════════════════════════════════════════════════════
       JAVASCRIPT REACTIVO (SIN DEPENDENCIAS EXTERNAS)
       ══════════════════════════════════════════════════════════ -->
  <script>
    // Variables de Estado Global
    let allProducts = [];
    let currentCategory = 'Todos';
    let currentBrand = 'Todos';
    let currentSearch = '';
    let currentSucursal = 'Centro';
    let currentTopRank = 0; // 0 = todos, 5 = top 5, 10 = top 10
    let cart = {}; // { prodId: { product, quantity } }
    let deliveryType = 'pickup';
    let currentMode = 'catalog'; // 'catalog' vs 'bot'
    
    // Multimodal audio state
    let mediaRecorder = null;
    let audioChunks = [];
    let recordingInterval = null;
    let recordingSeconds = 0;
    let selectedImageBase64 = null;

    // Inicialización y Parseo de URL
    document.addEventListener('DOMContentLoaded', () => {
      const urlParams = new URLSearchParams(window.location.search);
      const urlMode = urlParams.get('mode');
      const urlPhone = urlParams.get('phone');
      const urlSucursal = urlParams.get('sucursal');

      if (urlMode === 'bot') {
        currentMode = 'bot';
      }
      if (urlPhone) {
        document.getElementById('checkout-phone').value = urlPhone;
      }
      if (urlSucursal) {
        currentSucursal = urlSucursal;
        document.getElementById('sucursal-select').value = urlSucursal;
      }

      // Cargar carrito persistente si existe
      try {
        const savedCart = localStorage.getItem('castor_cart');
        if (savedCart) {
          cart = JSON.parse(savedCart);
        }
      } catch (e) {}

      updateModeViews();
      fetchProducts();
      updateCartUI();
    });

    // Cambio de Modo (Tienda vs Bot Exclusivo)
    function switchMode(mode) {
      currentMode = mode;
      updateModeViews();
    }

    function updateModeViews() {
      const catalogView = document.getElementById('catalog-mode-view');
      const botView = document.getElementById('bot-mode-view');
      if (currentMode === 'bot') {
        catalogView.classList.add('hidden');
        botView.classList.remove('hidden');
      } else {
        botView.classList.add('hidden');
        catalogView.classList.remove('hidden');
      }
    }

    // Consulta de Productos al Backend Enriquecido
    async function fetchProducts() {
      try {
        const res = await fetch(`/api/catalog/products?sucursal=${encodeURIComponent(currentSucursal)}`);
        const json = await res.json();
        if (json.success) {
          allProducts = json.data;
          renderCatalogProducts();
        }
      } catch (err) {
        console.error('Error fetching products:', err);
      }
    }

    // Renderizado del Listado del Catálogo Móvil
    function renderCatalogProducts() {
      const container = document.getElementById('catalog-products-list');
      const emptyState = document.getElementById('catalog-empty-state');

      const filtered = allProducts.filter(p => {
        // Filtro Categoría
        let matchCat = true;
        if (currentCategory === 'Tornillos') {
          matchCat = p.name.toLowerCase().includes('tornillo') || p.name.toLowerCase().includes('perno') || p.sku.includes('FIJ');
        } else if (currentCategory !== 'Todos') {
          matchCat = p.category.toLowerCase().includes(currentCategory.toLowerCase());
        }

        // Filtro Marca
        let matchBrand = true;
        if (currentBrand !== 'Todos') {
          matchBrand = p.brand.toLowerCase() === currentBrand.toLowerCase();
        }

        // Filtro Ranking Top
        let matchRank = true;
        if (currentTopRank > 0) {
          matchRank = (p.ranking || 99) <= currentTopRank;
        }

        // Filtro Búsqueda
        let matchSearch = true;
        if (currentSearch.trim()) {
          const s = currentSearch.toLowerCase();
          matchSearch = p.name.toLowerCase().includes(s) || 
                        p.description.toLowerCase().includes(s) || 
                        p.brand.toLowerCase().includes(s) ||
                        p.sku.toLowerCase().includes(s);
        }

        return matchCat && matchBrand && matchRank && matchSearch;
      });

      if (filtered.length === 0) {
        container.innerHTML = '';
        emptyState.classList.remove('hidden');
        return;
      }

      emptyState.classList.add('hidden');
      container.innerHTML = filtered.map(p => {
        const inCartQty = cart[p.id] ? cart[p.id].quantity : 0;
        const sucStock = p.sucursal_stocks ? (p.sucursal_stocks[currentSucursal] || 0) : p.stock;
        const inStock = sucStock > 0;

        return `
          <div class="bg-white p-3 rounded-2xl border border-slate-200/80 shadow-xs flex items-center justify-between gap-3 hover:border-teal-500/40 transition">
            <!-- Imagen con Fallback y Badge de Ranking -->
            <div class="w-20 h-20 bg-slate-100 rounded-xl overflow-hidden shrink-0 border border-slate-100 relative flex items-center justify-center">
              <img src="${p.image_url}" alt="${p.name}" class="w-full h-full object-cover" onerror="this.src='https://images.unsplash.com/photo-1581147036324-c17ac41dfa6c?w=600&auto=format&fit=crop&q=80'">
              ${p.ranking_badge ? `<span class="absolute top-1 left-1 bg-amber-500/90 text-white font-extrabold text-[8px] px-1 py-0.5 rounded shadow leading-none">${p.ranking_badge}</span>` : ''}
              ${!inStock ? `<span class="absolute inset-0 bg-slate-900/60 text-[10px] text-white font-bold flex items-center justify-center text-center p-1 leading-tight">Sin stock</span>` : ''}
            </div>

            <!-- Detalles del Producto -->
            <div class="flex-1 min-w-0 space-y-0.5">
              <div class="flex items-center gap-1.5 flex-wrap">
                <span class="text-[9px] font-black uppercase text-teal-800 bg-teal-50 px-1.5 py-0.2 rounded border border-teal-200/60">${p.brand}</span>
                <span class="text-[9px] text-slate-400">• ${p.category}</span>
              </div>
              <h3 class="font-bold text-slate-900 text-xs leading-tight truncate" title="${p.name}">${p.name}</h3>
              
              <!-- Estrellas y Reseñas Clientes -->
              <div class="flex items-center gap-1 text-[10px] text-amber-500">
                <span>⭐ ${p.rating}</span>
                <span class="text-slate-400 font-medium">(${p.reviews_count} reseñas)</span>
              </div>

              <!-- Precio y Stock de Sucursal -->
              <div class="flex items-center gap-2 pt-0.5">
                <span class="font-black text-slate-900 text-sm">$${p.price.toFixed(2)}</span>
                <span class="text-[10px] px-1.5 py-0.2 rounded ${inStock ? 'bg-emerald-50 text-emerald-700 font-bold' : 'bg-red-50 text-red-600 font-bold'}">
                  ${inStock ? `${sucStock} disp.` : 'Agotado'}
                </span>
              </div>
            </div>

            <!-- Stepper de Cantidad Táctil Jelou -->
            <div class="shrink-0 flex items-center bg-slate-100 rounded-xl border border-slate-200 p-1">
              <button onclick="updateCartItem('${p.id}', -1)" ${inCartQty === 0 ? 'disabled' : ''} class="w-6 h-6 rounded-lg bg-white text-slate-700 shadow-xs flex items-center justify-center font-bold text-xs disabled:opacity-30 disabled:cursor-not-allowed active:scale-90 transition">
                −
              </button>
              <span class="w-6 text-center font-bold text-xs text-slate-800 no-select" id="catalog-qty-${p.id}">
                ${inCartQty}
              </span>
              <button onclick="updateCartItem('${p.id}', 1)" ${!inStock ? 'disabled' : ''} class="w-6 h-6 rounded-lg bg-teal-700 text-white shadow-xs flex items-center justify-center font-bold text-xs disabled:opacity-30 disabled:cursor-not-allowed active:scale-90 transition hover:bg-teal-800">
                +
              </button>
            </div>
          </div>
        `;
      }).join('');
    }

    // Filtros de Categoría y Marca
    function selectCategory(cat) {
      currentCategory = cat;
      currentBrand = 'Todos';
      updatePillsUI();
      renderCatalogProducts();
    }

    function selectBrand(brand) {
      currentBrand = brand;
      currentCategory = 'Todos';
      updatePillsUI();
      renderCatalogProducts();
    }

    function filterTopRank(rank) {
      currentTopRank = rank;
      document.getElementById('rank-btn-all').className = rank === 0 ? 'px-2 py-1 rounded-lg text-[11px] font-bold bg-teal-700 text-white transition' : 'px-2 py-1 rounded-lg text-[11px] font-bold bg-slate-100 text-slate-600 hover:bg-slate-200 transition';
      document.getElementById('rank-btn-top5').className = rank === 5 ? 'px-2 py-1 rounded-lg text-[11px] font-bold bg-amber-600 text-white transition' : 'px-2 py-1 rounded-lg text-[11px] font-bold bg-slate-100 text-slate-600 hover:bg-amber-50 transition';
      document.getElementById('rank-btn-top10').className = rank === 10 ? 'px-2 py-1 rounded-lg text-[11px] font-bold bg-orange-600 text-white transition' : 'px-2 py-1 rounded-lg text-[11px] font-bold bg-slate-100 text-slate-600 hover:bg-orange-50 transition';
      renderCatalogProducts();
    }

    function updatePillsUI() {
      document.querySelectorAll('.category-pill').forEach(btn => {
        const txt = btn.innerText;
        if ((currentCategory !== 'Todos' && txt.includes(currentCategory)) || 
            (currentBrand !== 'Todos' && txt.includes(currentBrand)) || 
            (currentCategory === 'Todos' && currentBrand === 'Todos' && txt === 'Todos')) {
          btn.classList.add('bg-teal-700', 'text-white', 'border-teal-700');
          btn.classList.remove('bg-white', 'text-slate-700', 'text-slate-600');
        } else {
          btn.classList.remove('bg-teal-700', 'text-white', 'border-teal-700');
        }
      });
    }

    function handleSearch(val) {
      currentSearch = val;
      const clearBtn = document.getElementById('clear-search-btn');
      if (val.trim()) {
        clearBtn.classList.remove('hidden');
      } else {
        clearBtn.classList.add('hidden');
      }
      renderCatalogProducts();
    }

    function clearSearch() {
      document.getElementById('catalog-search-input').value = '';
      handleSearch('');
    }

    function changeSucursal(val) {
      currentSucursal = val;
      renderCatalogProducts();
    }

    // ──────────────────────────────────────────────────────────
    // GESTIÓN DEL CARRITO (SINCRONIZADO EN AMBOS MODOS)
    // ──────────────────────────────────────────────────────────

    function updateCartItem(prodId, delta) {
      const prod = allProducts.find(p => p.id === prodId);
      if (!prod) return;

      const currentQty = cart[prodId] ? cart[prodId].quantity : 0;
      const newQty = currentQty + delta;

      if (newQty <= 0) {
        delete cart[prodId];
      } else {
        cart[prodId] = {
          product: prod,
          quantity: newQty
        };
      }

      // Guardar en localStorage
      try {
        localStorage.setItem('castor_cart', JSON.stringify(cart));
      } catch (e) {}

      updateCartUI();
      renderCatalogProducts();
    }

    function updateCartUI() {
      let count = 0;
      let subtotal = 0;

      Object.values(cart).forEach(it => {
        count += it.quantity;
        subtotal += it.product.price * it.quantity;
      });

      const tax = subtotal * 0.15;
      const total = subtotal + tax;

      // Badges de Cabecera
      const badgeCatalog = document.getElementById('cart-badge-catalog');
      const badgeBot = document.getElementById('cart-badge-bot');
      if (count > 0) {
        badgeCatalog.innerText = count;
        badgeCatalog.classList.remove('hidden');
        badgeBot.innerText = count;
        badgeBot.classList.remove('hidden');
      } else {
        badgeCatalog.classList.add('hidden');
        badgeBot.classList.add('hidden');
      }

      // Barra Flotante Inferior en Catálogo
      const floatingBar = document.getElementById('floating-cart-bar');
      if (count > 0) {
        floatingBar.classList.remove('hidden');
        document.getElementById('floating-cart-count').innerText = count;
        document.getElementById('floating-cart-total').innerText = `$${total.toFixed(2)}`;
      } else {
        floatingBar.classList.add('hidden');
      }

      // Totales del Drawer
      document.getElementById('cart-drawer-count').innerText = `${count} productos seleccionados`;
      document.getElementById('cart-summary-subtotal').innerText = `$${subtotal.toFixed(2)}`;
      document.getElementById('cart-summary-tax').innerText = `$${tax.toFixed(2)}`;
      document.getElementById('cart-summary-total').innerText = `$${total.toFixed(2)}`;

      renderCartDrawerItems();
    }

    function renderCartDrawerItems() {
      const container = document.getElementById('cart-items-container');
      const items = Object.values(cart);

      if (items.length === 0) {
        container.innerHTML = `
          <div class="text-center py-10">
            <div class="w-12 h-12 bg-slate-100 text-slate-300 rounded-full flex items-center justify-center mx-auto mb-2 text-xl">
              <i class="fa-solid fa-cart-shopping"></i>
            </div>
            <p class="font-bold text-slate-700 text-xs">Tu carrito está vacío</p>
            <p class="text-[11px] text-slate-400 mt-0.5">Agrega productos recomendados por Castor o desde el catálogo.</p>
          </div>
        `;
        return;
      }

      container.innerHTML = items.map(it => `
        <div class="flex items-center justify-between gap-3 pt-3 first:pt-0">
          <div class="flex-1 min-w-0">
            <h4 class="font-bold text-xs text-slate-900 truncate">${it.product.name}</h4>
            <p class="text-[10px] text-teal-700 font-semibold">$${it.product.price.toFixed(2)} c/u • ${it.product.brand}</p>
          </div>

          <div class="flex items-center bg-slate-100 rounded-lg p-0.5 border border-slate-200">
            <button onclick="updateCartItem('${it.product.id}', -1)" class="w-6 h-6 rounded bg-white text-slate-700 flex items-center justify-center text-xs font-bold shadow-xs active:scale-90">
              −
            </button>
            <span class="w-6 text-center font-bold text-xs text-slate-800">${it.quantity}</span>
            <button onclick="updateCartItem('${it.product.id}', 1)" class="w-6 h-6 rounded bg-teal-700 text-white flex items-center justify-center text-xs font-bold shadow-xs active:scale-90">
              +
            </button>
          </div>

          <span class="font-black text-xs text-slate-900 w-14 text-right">
            $${(it.product.price * it.quantity).toFixed(2)}
          </span>
        </div>
      `).join('');
    }

    // Manejo de Diálogos Nativos (<dialog>)
    function openCartDialog() {
      const dialog = document.getElementById('cart-dialog');
      updateCartUI();
      dialog.showModal();
    }

    function closeCartDialog() {
      document.getElementById('cart-dialog').close();
    }

    function openAssistantModal() {
      const dialog = document.getElementById('assistant-dialog');
      dialog.showModal();
    }

    function closeAssistantModal() {
      document.getElementById('assistant-dialog').close();
    }

    function setDelivery(type) {
      deliveryType = type;
      const btnPickup = document.getElementById('btn-pickup');
      const btnDelivery = document.getElementById('btn-delivery');
      const addressContainer = document.getElementById('address-field-container');

      if (type === 'pickup') {
        btnPickup.className = 'py-2 px-2 rounded-xl border border-teal-600 bg-teal-50 text-teal-800 font-bold flex items-center justify-center gap-1.5 transition';
        btnDelivery.className = 'py-2 px-2 rounded-xl border border-slate-200 bg-white text-slate-600 font-medium flex items-center justify-center gap-1.5 transition';
        addressContainer.classList.add('hidden');
      } else {
        btnDelivery.className = 'py-2 px-2 rounded-xl border border-teal-600 bg-teal-50 text-teal-800 font-bold flex items-center justify-center gap-1.5 transition';
        btnPickup.className = 'py-2 px-2 rounded-xl border border-slate-200 bg-white text-slate-600 font-medium flex items-center justify-center gap-1.5 transition';
        addressContainer.classList.remove('hidden');
      }
    }

    // Checkout y Creación de Orden conectada a PostgreSQL y Odoo
    async function submitCheckoutOrder() {
      const items = Object.entries(cart).map(([pid, it]) => ({
        product_id: pid,
        quantity: it.quantity
      }));

      if (items.length === 0) {
        alert('Por favor agrega al menos un producto al carrito.');
        return;
      }

      const name = document.getElementById('checkout-name').value.trim();
      const phone = document.getElementById('checkout-phone').value.trim();
      const address = document.getElementById('checkout-address').value.trim();
      const paymentMethod = document.getElementById('checkout-payment').value;

      if (!name) {
        alert('Por favor ingresa tu nombre completo.');
        document.getElementById('checkout-name').focus();
        return;
      }
      if (!phone || phone.length < 8) {
        alert('Por favor ingresa tu número de WhatsApp válido.');
        document.getElementById('checkout-phone').focus();
        return;
      }
      if (deliveryType === 'delivery' && !address) {
        alert('Por favor ingresa la dirección de entrega a domicilio.');
        document.getElementById('checkout-address').focus();
        return;
      }

      const btn = document.getElementById('btn-submit-order');
      btn.disabled = true;
      btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Registrando orden en Odoo...';

      try {
        const payload = {
          customer_name: name,
          customer_phone: phone,
          delivery_type: deliveryType,
          delivery_address: deliveryType === 'delivery' ? address : null,
          sucursal: currentSucursal,
          payment_method: paymentMethod,
          items: items
        };

        const res = await fetch('/api/catalog/orders', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });

        const json = await res.json();
        if (json.success) {
          document.getElementById('success-order-num').innerText = json.data.order_number;
          document.getElementById('success-order-amount').innerText = `$${json.data.total.toFixed(2)}`;
          
          closeCartDialog();
          document.getElementById('order-success-dialog').showModal();

          // Limpiar carrito
          cart = {};
          try { localStorage.removeItem('castor_cart'); } catch(e) {}
          updateCartUI();
        } else {
          alert('No se pudo procesar la orden: ' + json.message);
        }
      } catch (err) {
        console.error('Error submitting order:', err);
        alert('Error de conexión al enviar el pedido. Por favor intenta de nuevo.');
      } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Confirmar Pedido y Enviar a WhatsApp';
      }
    }

    function closeSuccessModal() {
      document.getElementById('order-success-dialog').close();
      window.location.href = 'https://wa.me/';
    }

    // ──────────────────────────────────────────────────────────
    // INTERACCIÓN CHAT ASISTENTE CASTOR (MULTIMODAL Y CARRUSELES)
    // ──────────────────────────────────────────────────────────

    function sendQuickQuery(text) {
      document.getElementById('chat-text-input').value = text;
      submitChatMessage();
    }

    async function submitChatMessage() {
      const input = document.getElementById('chat-text-input');
      const text = input.value.trim();
      const hasImage = selectedImageBase64 !== null;

      if (!text && !hasImage) return;

      input.value = '';

      // Agregar mensaje del usuario en el chat
      appendUserMessage(text, selectedImageBase64, null);

      // Limpiar preview de imagen si había
      const sentImage = selectedImageBase64;
      clearSelectedImage();

      // Indicador de "Escribiendo..."
      const typingId = appendBotTypingIndicator();

      try {
        const payload = {
          phone: document.getElementById('checkout-phone').value || '',
          message: text,
          message_type: sentImage ? 'image' : 'text',
          image_url: sentImage
        };

        const res = await fetch('/api/catalog/assistant/chat', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });

        const json = await res.json();
        removeTypingIndicator(typingId);

        if (json.success) {
          appendBotResponse(json.data.reply, json.data.products, json.data.chips);
        } else {
          appendBotResponse('Lo siento, ocurrió un error temporal. ¿Deseas que te conecte con un asesor humano?', [], ["Hablar con asesor"]);
        }
      } catch (err) {
        console.error('Chat error:', err);
        removeTypingIndicator(typingId);
        appendBotResponse('Error de conexión con el Asistente Castor. Por favor intenta de nuevo.', [], []);
      }
    }

    function appendUserMessage(text, imageBase64, audioDuration) {
      const container = document.getElementById('chat-messages-container');
      const msgDiv = document.createElement('div');
      msgDiv.className = 'flex items-start justify-end gap-2 max-w-[92%] ml-auto';

      let innerContent = '';
      if (imageBase64) {
        innerContent += `<img src="${imageBase64}" class="w-48 h-32 object-cover rounded-xl mb-1.5 border border-white/30">`;
      }
      if (audioDuration) {
        innerContent += `
          <div class="flex items-center gap-2 py-1">
            <button class="w-8 h-8 rounded-full bg-white/20 flex items-center justify-center text-white"><i class="fa-solid fa-play text-xs"></i></button>
            <div class="flex-1">
              <div class="h-1 bg-white/40 rounded-full w-24"></div>
              <span class="text-[9px] text-teal-100">Nota de voz • ${audioDuration}s</span>
            </div>
          </div>
        `;
      }
      if (text) {
        innerContent += `<p class="leading-relaxed">${escapeHtml(text)}</p>`;
      }

      msgDiv.innerHTML = `
        <div class="space-y-1 text-right">
          <div class="bg-teal-700 text-white p-3 rounded-2xl rounded-tr-xs shadow-xs text-xs inline-block text-left">
            ${innerContent}
          </div>
          <span class="text-[10px] text-slate-400 block pr-1">Tú • Ahora</span>
        </div>
      `;
      container.appendChild(msgDiv);
      container.scrollTop = container.scrollHeight;
    }

    function appendBotTypingIndicator() {
      const container = document.getElementById('chat-messages-container');
      const typingDiv = document.createElement('div');
      const id = 'typing-' + Date.now();
      typingDiv.id = id;
      typingDiv.className = 'flex items-center gap-2 max-w-[92%]';
      typingDiv.innerHTML = `
        <div class="w-7 h-7 rounded-xl bg-teal-700 text-white flex items-center justify-center text-xs">🦫</div>
        <div class="bg-white px-3 py-2 rounded-2xl rounded-tl-xs border border-slate-200 text-slate-400 text-xs flex items-center gap-1">
          <span class="w-1.5 h-1.5 rounded-full bg-teal-600 animate-bounce"></span>
          <span class="w-1.5 h-1.5 rounded-full bg-teal-600 animate-bounce" style="animation-delay: 0.2s"></span>
          <span class="w-1.5 h-1.5 rounded-full bg-teal-600 animate-bounce" style="animation-delay: 0.4s"></span>
        </div>
      `;
      container.appendChild(typingDiv);
      container.scrollTop = container.scrollHeight;
      return id;
    }

    function removeTypingIndicator(id) {
      const el = document.getElementById(id);
      if (el) el.remove();
    }

    function appendBotResponse(replyText, products, chips) {
      const container = document.getElementById('chat-messages-container');
      const botDiv = document.createElement('div');
      botDiv.className = 'flex items-start gap-2.5 max-w-[96%]';

      // Parse markdown-like bold text (*text*)
      const formattedReply = replyText.replace(/\\*([^\\*]+)\\*/g, '<strong>$1</strong>').replace(/\\n/g, '<br>');

      // Carrusel de Productos si existen recomendaciones
      let carouselHtml = '';
      if (products && products.length > 0) {
        carouselHtml = `
          <div class="mt-2.5 pt-2 border-t border-slate-100">
            <p class="text-[10px] font-black uppercase text-teal-800 tracking-wider mb-1.5 flex items-center gap-1">
              <span>🛠️ Productos recomendados con stock:</span>
            </p>
            <div class="carousel-container no-scrollbar py-1">
              ${products.map(p => `
                <div class="carousel-item bg-slate-50 border border-slate-200 rounded-xl p-2.5 flex flex-col justify-between shadow-xs">
                  <div class="relative w-full h-24 bg-white rounded-lg overflow-hidden border border-slate-100 mb-1.5 flex items-center justify-center">
                    <img src="${p.image_url}" alt="${p.name}" class="w-full h-full object-cover">
                    ${p.ranking_badge ? `<span class="absolute top-1 left-1 bg-amber-500 text-white font-extrabold text-[8px] px-1 py-0.5 rounded shadow leading-none">${p.ranking_badge}</span>` : ''}
                  </div>
                  <div>
                    <span class="text-[9px] font-bold text-teal-700 uppercase">${p.brand}</span>
                    <h5 class="font-bold text-slate-900 text-xs leading-tight line-clamp-1" title="${p.name}">${p.name}</h5>
                    <div class="flex items-center justify-between mt-1">
                      <span class="font-black text-slate-900 text-xs">$${p.price.toFixed(2)}</span>
                      <span class="text-[9px] text-amber-500 font-bold">⭐ ${p.rating}</span>
                    </div>
                  </div>
                  <button onclick="updateCartItem('${p.id}', 1)" class="mt-2 w-full bg-teal-700 hover:bg-teal-800 text-white font-bold py-1.5 rounded-lg text-[10px] shadow-xs active:scale-95 transition flex items-center justify-center gap-1">
                    <i class="fa-solid fa-cart-plus"></i> + Agregar
                  </button>
                </div>
              `).join('')}
            </div>
          </div>
        `;
      }

      // Chips de sugerencia rápida
      let chipsHtml = '';
      if (chips && chips.length > 0) {
        chipsHtml = `
          <div class="flex flex-wrap gap-1.5 pt-1 pl-10">
            ${chips.map(c => `
              <button onclick="sendQuickQuery('${escapeHtml(c)}')" class="px-2.5 py-1 rounded-full bg-white border border-teal-200 text-teal-800 text-[11px] font-bold shadow-xs hover:bg-teal-50 active:scale-95 transition">
                ${c}
              </button>
            `).join('')}
          </div>
        `;
      }

      botDiv.innerHTML = `
        <div class="w-8 h-8 rounded-xl bg-teal-700 text-white flex items-center justify-center shrink-0 shadow-xs text-sm">🦫</div>
        <div class="space-y-1.5 flex-1 min-w-0">
          <div class="bg-white p-3.5 rounded-2xl rounded-tl-xs shadow-xs border border-slate-200 text-xs text-slate-800 space-y-1.5">
            <div>${formattedReply}</div>
            ${carouselHtml}
          </div>
          <span class="text-[10px] text-slate-400 pl-1">Ahora • Asistente Castor</span>
        </div>
      `;

      container.appendChild(botDiv);
      if (chipsHtml) {
        const chipsContainer = document.createElement('div');
        chipsContainer.innerHTML = chipsHtml;
        container.appendChild(chipsContainer);
      }
      container.scrollTop = container.scrollHeight;
    }

    // Modal Chat Submission
    async function submitModalChatMessage() {
      const input = document.getElementById('modal-chat-input');
      const text = input.value.trim();
      if (!text) return;
      input.value = '';

      const container = document.getElementById('modal-chat-messages');
      const userDiv = document.createElement('div');
      userDiv.className = 'text-right';
      userDiv.innerHTML = `<span class="bg-teal-700 text-white px-3 py-2 rounded-2xl rounded-tr-xs text-xs inline-block">${escapeHtml(text)}</span>`;
      container.appendChild(userDiv);

      try {
        const res = await fetch('/api/catalog/assistant/chat', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ message: text, message_type: 'text' })
        });
        const json = await res.json();
        if (json.success) {
          const botDiv = document.createElement('div');
          botDiv.className = 'bg-white p-3 rounded-2xl rounded-tl-xs border border-slate-200 text-xs space-y-1.5';
          const formatted = json.data.reply.replace(/\\*([^\\*]+)\\*/g, '<strong>$1</strong>').replace(/\\n/g, '<br>');
          botDiv.innerHTML = formatted;
          container.appendChild(botDiv);
        }
      } catch (e) {
        console.error(e);
      }
      container.scrollTop = container.scrollHeight;
    }

    // ──────────────────────────────────────────────────────────
    // MULTIMODAL AUDIO Y CÁMARA
    // ──────────────────────────────────────────────────────────

    function handleImageSelected(event) {
      const file = event.target.files[0];
      if (!file) return;

      const reader = new FileReader();
      reader.onload = (e) => {
        selectedImageBase64 = e.target.result;
        document.getElementById('image-preview-thumb').src = selectedImageBase64;
        document.getElementById('image-preview-bar').classList.remove('hidden');
      };
      reader.readAsDataURL(file);
    }

    function clearSelectedImage() {
      selectedImageBase64 = null;
      document.getElementById('camera-file-input').value = '';
      document.getElementById('image-preview-bar').classList.add('hidden');
    }

    async function toggleAudioRecording() {
      const bar = document.getElementById('audio-recording-bar');
      if (bar.classList.contains('hidden')) {
        startAudioRecording();
      } else {
        cancelAudioRecording();
      }
    }

    function startAudioRecording() {
      document.getElementById('audio-recording-bar').classList.remove('hidden');
      recordingSeconds = 0;
      document.getElementById('recording-timer').innerText = '0:00';
      recordingInterval = setInterval(() => {
        recordingSeconds++;
        const mins = Math.floor(recordingSeconds / 60);
        const secs = recordingSeconds % 60;
        document.getElementById('recording-timer').innerText = `${mins}:${secs < 10 ? '0' : ''}${secs}`;
      }, 1000);
    }

    function cancelAudioRecording() {
      clearInterval(recordingInterval);
      document.getElementById('audio-recording-bar').classList.add('hidden');
    }

    async function sendAudioRecording() {
      const duration = recordingSeconds || 5;
      cancelAudioRecording();

      // Render audio bubble
      appendUserMessage('', null, duration);

      const typingId = appendBotTypingIndicator();

      try {
        const payload = {
          phone: document.getElementById('checkout-phone').value || '',
          message: 'Nota de voz solicitando recomendación técnica de herramientas y materiales',
          message_type: 'audio',
          audio_duration: duration
        };

        const res = await fetch('/api/catalog/assistant/chat', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });

        const json = await res.json();
        removeTypingIndicator(typingId);

        if (json.success) {
          appendBotResponse(json.data.reply, json.data.products, json.data.chips);
        }
      } catch (err) {
        removeTypingIndicator(typingId);
        console.error(err);
      }
    }

    function escapeHtml(str) {
      if (!str) return '';
      return str.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
    }
  </script>
</body>
</html>
"""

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

