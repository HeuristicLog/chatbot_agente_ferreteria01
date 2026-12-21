<?php

namespace App\Services;

use App\Models\WhatsappMessage;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Motor de Análisis de Textos y Preguntas de WhatsApp (estilo Chatwoot Analytics).
 * Desglosa las preguntas reales de los clientes por:
 *   1) Día (YYYY-MM-DD)
 *   2) Número / Canal de WhatsApp (phone_number_id / display_phone_number)
 *   3) Chat / Cliente (customer_phone + customer_name)
 *   4) Categoría / Intención comercial detectada
 */
class QuestionAnalyticsService
{
    /**
     * Patrones interrogativos en español para detectar preguntas aunque el usuario no use signos "?".
     */
    private const QUESTION_PATTERNS = [
        '?', '¿', 'cuanto', 'cuánto', 'cuantos', 'cuántos', 'cuanta', 'cuánta',
        'precio', 'precios', 'cuesta', 'valor', 'cotizacion', 'cotización', 'cotizar',
        'tienen', 'tiene', 'hay ', 'disponible', 'disponibilidad', 'stock',
        'donde', 'dónde', 'ubicacion', 'ubicación', 'direccion', 'dirección', 'sucursal',
        'horario', 'horarios', 'abren', 'cierran', 'atienden',
        'envio', 'envío', 'envios', 'envíos', 'domicilio', 'entrega', 'entregan', 'despacho',
        'como ', 'cómo ', 'cual ', 'cuál ', 'que ', 'qué ', 'cuando', 'cuándo', 'quien', 'quién',
        'puedo', 'pueden', 'podrian', 'podrían', 'acepta', 'aceptan', 'pago', 'transferencia', 'tarjeta',
        'factura', 'garantia', 'garantía', 'necesito saber', 'me informa', 'me ayuda', 'info ',
    ];

    /**
     * Taxonomía de categorías de negocio (alineada con la clasificación de Chatwoot).
     */
    private const CATEGORY_KEYWORDS = [
        'precios-cotizacion' => [
            'precio', 'precios', 'cuanto', 'cuánto', 'cuesta', 'valor', 'cotizacion', 'cotización',
            'cotizar', 'presupuesto', 'descuento', 'oferta', 'promocion', 'promoción', 'factura',
        ],
        'stock-disponibilidad' => [
            'tienen', 'disponible', 'disponibilidad', 'stock', 'hay ', 'existe', 'queda', 'quedan',
        ],
        'envios-entregas' => [
            'envio', 'envío', 'envios', 'envíos', 'domicilio', 'entrega', 'entregan', 'despacho',
            'pedido', 'orden', 'seguimiento', 'llego', 'llegó', 'demora',
        ],
        'horarios-sucursales' => [
            'horario', 'horarios', 'abren', 'cierran', 'abierto', 'donde', 'dónde',
            'ubicacion', 'ubicación', 'direccion', 'dirección', 'sucursal', 'local', 'tienda',
        ],
        'construccion' => [
            'cemento', 'varilla', 'adelca', 'holcim', 'selvalegre', 'arena', 'ripio',
            'bloque', 'ladrillo', 'obra', 'hierro', 'viga', 'malla', 'alambre', 'hormigon',
        ],
        'herramientas' => [
            'herramienta', 'taladro', 'amoladora', 'makita', 'dewalt', 'stanley', 'truper',
            'bosch', 'sierra', 'pulidora', 'rotomartillo', 'disco', 'destornillador', 'llave',
            'alicate', 'martillo', 'inversora', 'soldadora',
        ],
        'electricidad' => [
            'cable', 'cables', 'breaker', 'tomacorriente', 'enchufe', 'indeco', 'schneider',
            'electricidad', 'electrico', 'eléctrico', 'foco', 'led', 'interruptor', 'voltaje', 'canaleta',
        ],
        'plomeria' => [
            'tubo', 'tubos', 'pvc', 'plastigama', 'griferia', 'grifería', 'plomeria', 'plomería',
            'briggs', 'codo', 'desague', 'desagüe', 'valvula', 'válvula', 'bomba', 'tanque', 'inodoro',
        ],
        'pinturas' => [
            'pintura', 'pinturas', 'esmalte', 'latex', 'látex', 'vinilac', 'condor',
            'brocha', 'rodillo', 'thinner', 'sellador', 'laca', 'barniz',
        ],
        'pagos-cartera' => [
            'pago', 'pagar', 'transferencia', 'tarjeta', 'credito', 'crédito', 'efectivo', 'cuenta', 'saldo',
        ],
        'asesor-humano' => [
            'asesor', 'asesora', 'humano', 'agente', 'persona', 'vendedor', 'llamar', 'hablar con alguien',
        ],
    ];

    public function analyze(int $companyId, array $filters = []): array
    {
        $from = !empty($filters['from'])
            ? Carbon::parse($filters['from'])->startOfDay()
            : Carbon::now()->subDays(30)->startOfDay();
        $to = !empty($filters['to'])
            ? Carbon::parse($filters['to'])->endOfDay()
            : Carbon::now()->endOfDay();

        $channelId = !empty($filters['channel_id']) ? (int) $filters['channel_id'] : null;
        $customerPhone = !empty($filters['customer_phone']) ? trim((string) $filters['customer_phone']) : null;
        $categoryFilter = !empty($filters['category']) ? trim((string) $filters['category']) : null;

        $query = WhatsappMessage::query()
            ->with([
                'conversation:id,uid,whatsapp_channel_id,contact_phone,contact_name,status',
                'conversation.channel:id,phone_number_id,display_phone,business_name',
            ])
            ->where('company_id', $companyId)
            ->where('direction', 'inbound')
            ->where('is_private_note', false)
            ->whereNotNull('body')
            ->where('body', '!=', '')
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('created_at');

        if ($channelId) {
            $query->whereHas('conversation', fn ($q) => $q->where('whatsapp_channel_id', $channelId));
        }

        if ($customerPhone) {
            $query->whereHas('conversation', fn ($q) => $q->where('contact_phone', 'ilike', "%{$customerPhone}%"));
        }

        $inboundMessages = $query->limit(2000)->get();

        $questions = [];
        $allInboundByDay = [];
        $allInboundByChannel = [];

        foreach ($inboundMessages as $msg) {
            $conv = $msg->conversation;
            $channel = $conv?->channel;
            $text = trim((string) $msg->body);
            $day = ($msg->sent_at ?? $msg->created_at)->format('Y-m-d');
            $chKey = $channel ? (string) $channel->id : 'unassigned';

            $allInboundByDay[$day] = ($allInboundByDay[$day] ?? 0) + 1;
            $allInboundByChannel[$chKey] = ($allInboundByChannel[$chKey] ?? 0) + 1;

            if (!$this->isQuestion($text)) {
                continue;
            }

            $categories = $this->classifyCategories($text);
            $primaryCategory = $categories[0];

            if ($categoryFilter && !in_array($categoryFilter, $categories, true)) {
                continue;
            }

            $questions[] = [
                'message_id' => $msg->id,
                'date' => $day,
                'timestamp' => ($msg->sent_at ?? $msg->created_at)->toIso8601String(),
                'channel_id' => $channel?->id,
                'channel_number' => $channel?->display_phone ?? $channel?->phone_number_id ?? 'Sin canal',
                'channel_name' => $channel?->business_name ?? 'Canal WhatsApp',
                'conversation_id' => $conv?->id,
                'customer_phone' => $conv?->contact_phone ?? 'Desconocido',
                'customer_name' => $conv?->contact_name ?? 'Cliente WhatsApp',
                'question_text' => $text,
                'primary_category' => $primaryCategory,
                'categories' => $categories,
            ];
        }

        $qCol = collect($questions);

        // 1. Agregación por Día
        $byDay = $qCol->groupBy('date')->map(function (Collection $items, string $day) use ($allInboundByDay) {
            $topCat = $items->countBy('primary_category')->sortDesc()->keys()->first() ?? 'otros';
            $totalIn = $allInboundByDay[$day] ?? $items->count();
            return [
                'date' => $day,
                'total_inbound_messages' => $totalIn,
                'questions_count' => $items->count(),
                'question_rate_pct' => $totalIn > 0 ? round(($items->count() / $totalIn) * 100, 1) : 0.0,
                'unique_customers' => $items->pluck('customer_phone')->unique()->count(),
                'active_channels' => $items->pluck('channel_number')->unique()->count(),
                'top_category' => $topCat,
            ];
        })->sortByDesc('date')->values();

        // 2. Agregación por Número / Canal de WhatsApp
        $byChannel = $qCol->groupBy(fn ($q) => (string) ($q['channel_id'] ?? 'unassigned'))
            ->map(function (Collection $items, string $chKey) use ($allInboundByChannel) {
                $first = $items->first();
                $totalIn = $allInboundByChannel[$chKey] ?? $items->count();
                return [
                    'channel_id' => $first['channel_id'],
                    'channel_number' => $first['channel_number'],
                    'channel_name' => $first['channel_name'],
                    'total_inbound_messages' => $totalIn,
                    'questions_count' => $items->count(),
                    'unique_customers' => $items->pluck('customer_phone')->unique()->count(),
                    'days_active' => $items->pluck('date')->unique()->count(),
                    'top_category' => $items->countBy('primary_category')->sortDesc()->keys()->first() ?? 'otros',
                ];
            })->sortByDesc('questions_count')->values();

        // 3. Agregación por Chat / Cliente (Número de cliente)
        $byCustomer = $qCol->groupBy('customer_phone')->map(function (Collection $items, string $phone) {
            $first = $items->first();
            $catCounts = $items->countBy('primary_category')->sortDesc();
            return [
                'customer_phone' => $phone,
                'customer_name' => $first['customer_name'],
                'conversation_id' => $first['conversation_id'],
                'channel_number' => $first['channel_number'],
                'questions_count' => $items->count(),
                'days_active' => $items->pluck('date')->unique()->count(),
                'last_question_at' => $first['timestamp'],
                'top_categories' => $catCounts->take(3)->keys()->values()->all(),
                'recent_questions' => $items->take(5)->map(fn ($q) => [
                    'date' => $q['date'],
                    'text' => $q['question_text'],
                    'category' => $q['primary_category'],
                ])->values()->all(),
            ];
        })->sortByDesc('questions_count')->values();

        // 4. Distribución por Categoría
        $byCategory = $qCol->countBy('primary_category')->sortDesc()->map(fn ($count, $cat) => [
            'category' => $cat,
            'count' => $count,
            'pct' => $qCol->count() > 0 ? round(($count / $qCol->count()) * 100, 1) : 0.0,
        ])->values();

        return [
            'range' => [
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
            ],
            'kpis' => [
                'total_inbound_messages' => $inboundMessages->count(),
                'total_questions' => $qCol->count(),
                'question_rate_pct' => $inboundMessages->count() > 0
                    ? round(($qCol->count() / $inboundMessages->count()) * 100, 1)
                    : 0.0,
                'unique_customers_asking' => $qCol->pluck('customer_phone')->unique()->count(),
                'active_channels' => $qCol->pluck('channel_number')->unique()->count(),
                'top_category' => $byCategory->first()['category'] ?? 'sin-datos',
            ],
            'by_day' => $byDay,
            'by_channel' => $byChannel,
            'by_customer' => $byCustomer,
            'by_category' => $byCategory,
            'questions_detail' => $qCol->take(150)->values(),
        ];
    }

    public function isQuestion(string $text): bool
    {
        $normalized = mb_strtolower(trim($text), 'UTF-8');
        if ($normalized === '' || mb_strlen($normalized, 'UTF-8') < 3) {
            return false;
        }

        foreach (self::QUESTION_PATTERNS as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        return false;
    }

    public function classifyCategories(string $text): array
    {
        $normalized = mb_strtolower($text, 'UTF-8');
        $matched = [];

        foreach (self::CATEGORY_KEYWORDS as $category => $keywords) {
            foreach ($keywords as $kw) {
                if (str_contains($normalized, $kw)) {
                    $matched[] = $category;
                    break;
                }
            }
        }

        return !empty($matched) ? $matched : ['consulta-general'];
    }
}
