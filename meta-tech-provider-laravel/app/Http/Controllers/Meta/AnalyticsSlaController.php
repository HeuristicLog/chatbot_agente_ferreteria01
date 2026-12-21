<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SlaMetricEvent;
use App\Models\SlaPolicy;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Services\AuditService;
use App\Services\QuestionAnalyticsService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * Analítica SLA (Service Level Agreement) al segundo y Auditoría Forense.
 */
class AnalyticsSlaController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;

        $events = SlaMetricEvent::with('agent:id,name,email')
            ->where('company_id', $companyId)
            ->orderByDesc('responded_at')
            ->limit(200)
            ->get();

        $firstResponses = $events->where('event_type', 'first_response');
        $resolutions = $events->where('event_type', 'resolution');

        $avgFirstSec = $firstResponses->count() > 0 ? (int) round($firstResponses->avg('response_seconds')) : 0;
        $avgAllSec = $events->count() > 0 ? (int) round($events->avg('response_seconds')) : 0;
        $avgResSec = $resolutions->count() > 0 ? (int) round($resolutions->avg('response_seconds')) : 0;

        $totalMeasured = $events->count();
        $breachedCount = $events->where('breached', true)->count();
        $compliancePct = $totalMeasured > 0 ? round((($totalMeasured - $breachedCount) / $totalMeasured) * 100, 1) : 100.0;

        // Métricas por agente
        $byAgent = $events->groupBy('agent_user_id')->map(function ($group) {
            $agent = $group->first()?->agent;
            $cnt = $group->count();
            $br = $group->where('breached', true)->count();
            return [
                'agent_id' => $agent?->id,
                'agent_name' => $agent?->name ?? 'Sistema / Sin asignar',
                'responses_count' => $cnt,
                'avg_response_seconds' => (int) round($group->avg('response_seconds')),
                'breached_count' => $br,
                'compliance_pct' => $cnt > 0 ? round((($cnt - $br) / $cnt) * 100, 1) : 100.0,
            ];
        })->values();

        $policies = SlaPolicy::where('company_id', $companyId)->orderBy('first_response_target_seconds')->get();
        $auditLogs = AuditLog::with('user:id,name,email')
            ->where('company_id', $companyId)
            ->orderByDesc('occurred_at')
            ->limit(50)
            ->get();

        $openChats = WhatsappConversation::where('company_id', $companyId)->where('status', 'open')->count();
        $breachedChats = WhatsappConversation::where('company_id', $companyId)->where('sla_status', 'breached')->count();

        return ApiResponse::ok([
            'kpis' => [
                'avg_first_response_seconds' => $avgFirstSec,
                'avg_response_seconds' => $avgAllSec,
                'avg_resolution_seconds' => $avgResSec,
                'sla_compliance_pct' => $compliancePct,
                'total_events_measured' => $totalMeasured,
                'breached_events' => $breachedCount,
                'open_conversations' => $openChats,
                'breached_conversations' => $breachedChats,
            ],
            'by_agent' => $byAgent,
            'recent_sla_events' => $events->take(30)->values(),
            'policies' => $policies,
            'audit_logs' => $auditLogs,
        ], 'Analítica SLA al segundo y auditoría forense cargadas.');
    }

    public function storePolicy(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'priority' => ['required', 'in:low,normal,high,urgent'],
            'first_response_target_seconds' => ['required', 'integer', 'min:10', 'max:86400'],
            'next_response_target_seconds' => ['required', 'integer', 'min:10', 'max:86400'],
            'resolution_target_seconds' => ['required', 'integer', 'min:60', 'max:604800'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los tiempos de la política SLA.', 422, null, null, null, $validator->errors());
        }

        $user = $request->user();
        $policy = SlaPolicy::create([
            'company_id' => $user->company_id,
            'name' => trim($request->input('name')),
            'priority' => $request->input('priority'),
            'first_response_target_seconds' => $request->integer('first_response_target_seconds'),
            'next_response_target_seconds' => $request->integer('next_response_target_seconds'),
            'resolution_target_seconds' => $request->integer('resolution_target_seconds'),
            'is_default' => false,
        ]);

        AuditService::record($user->company_id, $user->id, 'sla_policy.created', 'sla_policy', $policy->id, null, $policy->toArray(), $request);

        return ApiResponse::ok($policy, 'Política SLA creada.', 201);
    }

    public function agents(Request $request): JsonResponse
    {
        $agents = User::where('company_id', $request->user()->company_id)
            ->select('id', 'name', 'email', 'role')
            ->orderBy('name')
            ->get();

        return ApiResponse::ok($agents, 'Agentes de la empresa cargados.');
    }

    /**
     * Análisis de preguntas de WhatsApp por día, número/canal y chat/cliente.
     */
    public function questions(Request $request, QuestionAnalyticsService $analytics): JsonResponse
    {
        $result = $analytics->analyze($request->user()->company_id, [
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'channel_id' => $request->query('channel_id'),
            'customer_phone' => $request->query('customer_phone'),
            'category' => $request->query('category'),
        ]);

        return ApiResponse::ok($result, 'Análisis de preguntas por número, cliente y día generado.');
    }

    /**
     * Exportación CSV (UTF-8 BOM compatible con Excel) del detalle de preguntas.
     */
    public function exportQuestionsCsv(Request $request, QuestionAnalyticsService $analytics): Response
    {
        $result = $analytics->analyze($request->user()->company_id, [
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'channel_id' => $request->query('channel_id'),
            'customer_phone' => $request->query('customer_phone'),
            'category' => $request->query('category'),
        ]);

        $lines = [];
        $lines[] = ['Fecha', 'Timestamp', 'Canal_WhatsApp', 'Nombre_Canal', 'Cliente_Telefono', 'Cliente_Nombre', 'Categoria', 'Pregunta'];

        foreach ($result['questions_detail'] as $row) {
            $lines[] = [
                $row['date'],
                $row['timestamp'],
                $row['channel_number'],
                $row['channel_name'],
                $row['customer_phone'],
                $row['customer_name'],
                $row['primary_category'],
                str_replace(["\r", "\n"], ' ', $row['question_text']),
            ];
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "\xEF\xBB\xBF"); // UTF-8 BOM para Excel
        foreach ($lines as $line) {
            fputcsv($stream, $line);
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="octimel_preguntas_whatsapp.csv"',
        ]);
    }
}
