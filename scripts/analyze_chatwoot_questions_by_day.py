"""
Analizador de Preguntas de WhatsApp recolectadas por Chatwoot.
Genera reportes estructurados por:
  1) Día (YYYY-MM-DD)
  2) Número / Inbox de WhatsApp
  3) Chat / Cliente (teléfono + nombre + lista de preguntas)
  4) Detalle cronológico completo en CSV (UTF-8 BOM listo para Excel) y JSON.

Uso:
  $env:CHATWOOT_BASE_URL="https://app.chatwoot.com"
  $env:CHATWOOT_ACCOUNT_ID="193795"
  $env:CHATWOOT_API_TOKEN="<tu_token>"
  python scripts/analyze_chatwoot_questions_by_day.py
"""

import asyncio
import csv
import json
import os
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path

import httpx

CHATWOOT_BASE_URL = os.getenv("CHATWOOT_BASE_URL", "https://app.chatwoot.com").rstrip("/")
ACCOUNT_ID = os.getenv("CHATWOOT_ACCOUNT_ID", "")
API_TOKEN = os.getenv("CHATWOOT_API_TOKEN", "")
OUTPUT_DIR = Path(os.getenv("REPORT_OUTPUT_DIR", "reports/chatwoot_questions"))

QUESTION_PATTERNS = [
    "?", "¿", "cuanto", "cuánto", "cuantos", "cuántos", "precio", "precios",
    "cuesta", "valor", "cotizacion", "cotización", "cotizar", "tienen", "tiene",
    "hay ", "disponible", "stock", "donde", "dónde", "ubicacion", "ubicación",
    "direccion", "dirección", "horario", "abren", "cierran", "envio", "envío",
    "domicilio", "entrega", "despacho", "como ", "cómo ", "cual ", "cuál ",
    "que ", "qué ", "cuando", "cuándo", "puedo", "pueden", "aceptan", "pago",
    "transferencia", "factura", "garantia", "garantía", "me ayuda", "info ",
]

CATEGORY_KEYWORDS = {
    "precios-cotizacion": ["precio", "cuanto", "cuánto", "cuesta", "valor", "cotizacion", "cotización", "descuento", "factura"],
    "stock-disponibilidad": ["tienen", "disponible", "stock", "hay ", "queda"],
    "envios-entregas": ["envio", "envío", "domicilio", "entrega", "despacho", "pedido", "orden"],
    "horarios-sucursales": ["horario", "abren", "cierran", "donde", "dónde", "ubicacion", "direccion", "sucursal", "local"],
    "construccion": ["cemento", "varilla", "adelca", "holcim", "arena", "ripio", "bloque", "ladrillo", "hierro", "malla"],
    "herramientas": ["herramienta", "taladro", "amoladora", "makita", "dewalt", "stanley", "truper", "bosch", "sierra", "soldadora"],
    "electricidad": ["cable", "breaker", "tomacorriente", "enchufe", "foco", "led", "interruptor", "electrico", "eléctrico"],
    "plomeria": ["tubo", "pvc", "plastigama", "griferia", "grifería", "plomeria", "codo", "valvula", "bomba", "inodoro"],
    "pinturas": ["pintura", "esmalte", "latex", "látex", "brocha", "rodillo", "thinner", "sellador", "barniz"],
    "asesor-humano": ["asesor", "asesora", "humano", "agente", "persona", "vendedor", "llamar"],
}


def is_question(text: str) -> bool:
    t = (text or "").strip().lower()
    if len(t) < 3:
        return False
    return any(p in t for p in QUESTION_PATTERNS)


def classify_category(text: str) -> str:
    t = (text or "").lower()
    for cat, kws in CATEGORY_KEYWORDS.items():
        if any(kw in t for kw in kws):
            return cat
    return "consulta-general"


def unix_to_day(ts: int | float | None) -> tuple[str, str]:
    if not ts:
        now = datetime.now(timezone.utc)
        return now.strftime("%Y-%m-%d"), now.isoformat()
    dt = datetime.fromtimestamp(float(ts), tz=timezone.utc)
    return dt.strftime("%Y-%m-%d"), dt.isoformat()


async def run_analysis():
    if not ACCOUNT_ID or not API_TOKEN:
        raise SystemExit(
            "Faltan variables de entorno CHATWOOT_ACCOUNT_ID y CHATWOOT_API_TOKEN. "
            "Exportalas antes de ejecutar el script."
        )

    headers = {"api_access_token": API_TOKEN, "Content-Type": "application/json"}
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)

    questions_rows = []
    by_day = defaultdict(lambda: {"questions": 0, "customers": set(), "categories": Counter()})
    by_channel = defaultdict(lambda: {"questions": 0, "customers": set(), "categories": Counter()})
    by_customer = defaultdict(lambda: {"name": "", "channel": "", "questions": [], "categories": Counter()})

    async with httpx.AsyncClient(timeout=30.0) as client:
        page = 1
        while True:
            url = f"{CHATWOOT_BASE_URL}/api/v1/accounts/{ACCOUNT_ID}/conversations?page={page}&status=all"
            resp = await client.get(url, headers=headers)
            resp.raise_for_status()
            conversations = resp.json().get("data", {}).get("payload", [])
            if not conversations:
                break

            for conv in conversations:
                conv_id = conv.get("id")
                sender = conv.get("meta", {}).get("sender", {}) or {}
                customer_phone = sender.get("phone_number") or sender.get("identifier") or f"conv-{conv_id}"
                customer_name = sender.get("name") or "Cliente WhatsApp"
                inbox_id = conv.get("inbox_id", "sin-inbox")
                channel_label = f"Inbox-{inbox_id}"

                msg_url = f"{CHATWOOT_BASE_URL}/api/v1/accounts/{ACCOUNT_ID}/conversations/{conv_id}/messages"
                m_resp = await client.get(msg_url, headers=headers)
                if m_resp.status_code != 200:
                    continue

                for m in m_resp.json().get("payload", []):
                    # message_type == 0 => incoming (cliente)
                    if m.get("message_type") != 0 or m.get("private"):
                        continue
                    content = (m.get("content") or "").strip()
                    if not is_question(content):
                        continue

                    day, iso_ts = unix_to_day(m.get("created_at"))
                    category = classify_category(content)

                    questions_rows.append({
                        "date": day,
                        "timestamp_utc": iso_ts,
                        "channel": channel_label,
                        "conversation_id": conv_id,
                        "customer_phone": customer_phone,
                        "customer_name": customer_name,
                        "category": category,
                        "question_text": content,
                    })

                    by_day[day]["questions"] += 1
                    by_day[day]["customers"].add(customer_phone)
                    by_day[day]["categories"][category] += 1

                    by_channel[channel_label]["questions"] += 1
                    by_channel[channel_label]["customers"].add(customer_phone)
                    by_channel[channel_label]["categories"][category] += 1

                    by_customer[customer_phone]["name"] = customer_name
                    by_customer[customer_phone]["channel"] = channel_label
                    by_customer[customer_phone]["questions"].append({"date": day, "category": category, "text": content})
                    by_customer[customer_phone]["categories"][category] += 1

            page += 1
            if page > 25:
                break

    summary = {
        "generated_at_utc": datetime.now(timezone.utc).isoformat(),
        "total_questions": len(questions_rows),
        "unique_customers": len(by_customer),
        "by_day": [
            {
                "date": d,
                "questions_count": v["questions"],
                "unique_customers": len(v["customers"]),
                "top_category": v["categories"].most_common(1)[0][0] if v["categories"] else "consulta-general",
            }
            for d, v in sorted(by_day.items(), reverse=True)
        ],
        "by_channel": [
            {
                "channel": ch,
                "questions_count": v["questions"],
                "unique_customers": len(v["customers"]),
                "top_category": v["categories"].most_common(1)[0][0] if v["categories"] else "consulta-general",
            }
            for ch, v in sorted(by_channel.items(), key=lambda x: x[1]["questions"], reverse=True)
        ],
        "by_customer": [
            {
                "customer_phone": phone,
                "customer_name": v["name"],
                "channel": v["channel"],
                "questions_count": len(v["questions"]),
                "top_categories": [c for c, _ in v["categories"].most_common(3)],
                "questions": v["questions"][:10],
            }
            for phone, v in sorted(by_customer.items(), key=lambda x: len(x[1]["questions"]), reverse=True)
        ],
    }

    json_path = OUTPUT_DIR / "chatwoot_questions_report.json"
    csv_path = OUTPUT_DIR / "chatwoot_questions_detail.csv"

    json_path.write_text(json.dumps(summary, ensure_ascii=False, indent=2), encoding="utf-8")

    with csv_path.open("w", newline="", encoding="utf-8-sig") as f:
        writer = csv.DictWriter(
            f,
            fieldnames=["date", "timestamp_utc", "channel", "conversation_id", "customer_phone", "customer_name", "category", "question_text"],
        )
        writer.writeheader()
        writer.writerows(questions_rows)

    print(f"[OK] Preguntas analizadas: {len(questions_rows)} | Clientes únicos: {len(by_customer)}")
    print(f"[OK] JSON: {json_path}")
    print(f"[OK] CSV (Excel): {csv_path}")


if __name__ == "__main__":
    asyncio.run(run_analysis())
