<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\WhatsappChannel;
use App\Models\WhatsappTemplate;
use App\Services\MetaApiWrapper;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TemplateController extends Controller
{
    public function __construct(private readonly MetaApiWrapper $meta)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;
        $query = WhatsappTemplate::with('channel:id,business_name,phone_number_id,waba_id,connection_type')
            ->where('company_id', $companyId)
            ->orderByDesc('updated_at');

        if ($request->filled('channel_id')) {
            $query->where('whatsapp_channel_id', $request->integer('channel_id'));
        }

        return ApiResponse::ok($query->get(), 'Plantillas cargadas.');
    }

    /**
     * Ingresa una plantilla en BD local y opcionalmente la publica inmediatamente a Meta Graph API.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'whatsapp_channel_id' => ['required', 'integer'],
            'name' => ['required', 'regex:/^[a-z0-9_]+$/', 'max:128'],
            'category' => ['required', 'in:UTILITY,MARKETING,AUTHENTICATION'],
            'language' => ['required', 'string', 'max:16'],
            'header_text' => ['nullable', 'string', 'max:60'],
            'body_text' => ['required', 'string', 'max:1024'],
            'body_examples' => ['nullable', 'array'],
            'footer_text' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:3'],
            'publish_now' => ['sometimes', 'boolean'],
        ], [
            'name.regex' => 'El nombre de la plantilla solo puede contener minúsculas, números y guion bajo (ej. bienvenida_castor).',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los campos de la plantilla.', 422, null, null, null, $validator->errors());
        }

        $company = $request->user()->company;
        $channel = WhatsappChannel::where('company_id', $company->id)
            ->where('id', $request->integer('whatsapp_channel_id'))
            ->first();

        if (!$channel) {
            return ApiResponse::error('CHANNEL_NOT_FOUND', 'validation', 'El canal de WhatsApp seleccionado no pertenece a tu empresa.', 404);
        }

        $components = $this->buildMetaComponents($request->all());

        $template = WhatsappTemplate::updateOrCreate(
            [
                'whatsapp_channel_id' => $channel->id,
                'name' => $request->input('name'),
                'language' => $request->input('language'),
            ],
            [
                'company_id' => $company->id,
                'category' => strtoupper($request->input('category')),
                'components_json' => $components,
                'status' => 'DRAFT',
                'rejection_reason' => null,
            ]
        );

        if ($request->boolean('publish_now', false)) {
            return $this->publishTemplateToMeta($template, $channel, $company->metaConfig);
        }

        return ApiResponse::ok($template->fresh(), 'Plantilla guardada como borrador (DRAFT). Lista para publicar a Meta.', 201);
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        $company = $request->user()->company;
        $template = WhatsappTemplate::with('channel')
            ->where('company_id', $company->id)
            ->find($id);

        if (!$template || !$template->channel) {
            return ApiResponse::error('TEMPLATE_NOT_FOUND', 'validation', 'Plantilla no encontrada.', 404);
        }

        return $this->publishTemplateToMeta($template, $template->channel, $company->metaConfig);
    }

    /**
     * Edita una plantilla local y, si ya existe en Meta (meta_template_id), actualiza también en Meta Graph API.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $company = $request->user()->company;
        $template = WhatsappTemplate::with('channel')
            ->where('company_id', $company->id)
            ->find($id);

        if (!$template || !$template->channel) {
            return ApiResponse::error('TEMPLATE_NOT_FOUND', 'validation', 'Plantilla no encontrada.', 404);
        }

        $validator = Validator::make($request->all(), [
            'category' => ['required', 'in:UTILITY,MARKETING,AUTHENTICATION'],
            'header_text' => ['nullable', 'string', 'max:60'],
            'body_text' => ['required', 'string', 'max:1024'],
            'body_examples' => ['nullable', 'array'],
            'footer_text' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:3'],
            'sync_meta' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los campos de edición de la plantilla.', 422, null, null, null, $validator->errors());
        }

        $components = $this->buildMetaComponents($request->all());
        $newCategory = strtoupper($request->input('category'));

        if ($request->boolean('sync_meta', true) && $template->meta_template_id) {
            $res = $this->meta->updateTemplate(
                $template->channel,
                $template->meta_template_id,
                $newCategory,
                $components,
                $company->metaConfig
            );
            if (!$res['success']) {
                return ApiResponse::fromWrapperResult($res);
            }
        }

        $template->update([
            'category' => $newCategory,
            'components_json' => $components,
            'status' => $template->meta_template_id ? 'PENDING' : 'DRAFT',
            'last_synced_at' => now(),
        ]);

        return ApiResponse::ok($template->fresh(), "Plantilla '{$template->name}' actualizada correctamente.");
    }

    /**
     * Elimina una plantilla de forma segura (en Meta Graph API si estaba publicada y en PostgreSQL).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $company = $request->user()->company;
        $template = WhatsappTemplate::with('channel')
            ->where('company_id', $company->id)
            ->find($id);

        if (!$template) {
            return ApiResponse::error('TEMPLATE_NOT_FOUND', 'validation', 'Plantilla no encontrada.', 404);
        }

        $deletedFromMeta = false;
        if ($request->boolean('delete_from_meta', true) && $template->meta_template_id && $template->channel) {
            $res = $this->meta->deleteTemplate($template->channel, $template->name, $company->metaConfig);
            if ($res['success']) {
                $deletedFromMeta = true;
            } elseif (($res['error_code'] ?? '') !== 'META_TOKEN_EXPIRED') {
                // Si no es token expirado, reportar error controlado salvo que el usuario pida borrado local forzado
                if (!$request->boolean('force_local', false)) {
                    return ApiResponse::fromWrapperResult($res);
                }
            }
        }

        $name = $template->name;
        $template->delete();

        return ApiResponse::ok(
            ['deleted_name' => $name, 'deleted_from_meta' => $deletedFromMeta],
            $deletedFromMeta
                ? "Plantilla '{$name}' eliminada en Meta y en tu base de datos."
                : "Plantilla '{$name}' eliminada de tu base de datos local."
        );
    }

    public function syncFromMeta(Request $request): JsonResponse
    {
        $company = $request->user()->company;
        $channelId = $request->integer('channel_id');

        $channel = WhatsappChannel::where('company_id', $company->id)
            ->when($channelId, fn ($q) => $q->where('id', $channelId))
            ->first();

        if (!$channel) {
            return ApiResponse::error('CHANNEL_NOT_FOUND', 'validation', 'No hay canales conectados para sincronizar plantillas.', 404);
        }

        $res = $this->meta->listTemplates($channel, $company->metaConfig);
        if (!$res['success']) {
            return ApiResponse::fromWrapperResult($res);
        }

        $items = $res['data']['data'] ?? [];
        $synced = 0;

        foreach ($items as $item) {
            WhatsappTemplate::updateOrCreate(
                [
                    'whatsapp_channel_id' => $channel->id,
                    'name' => $item['name'],
                    'language' => $item['language'] ?? 'es',
                ],
                [
                    'company_id' => $company->id,
                    'meta_template_id' => $item['id'] ?? null,
                    'category' => $item['category'] ?? 'UTILITY',
                    'components_json' => $item['components'] ?? [],
                    'status' => $item['status'] ?? 'PENDING',
                    'rejection_reason' => $item['rejected_reason'] ?? null,
                    'last_synced_at' => now(),
                ]
            );
            $synced++;
        }

        return ApiResponse::ok([
            'synced_count' => $synced,
            'templates' => WhatsappTemplate::where('whatsapp_channel_id', $channel->id)->orderByDesc('updated_at')->get(),
        ], "Se sincronizaron {$synced} plantillas en vivo desde Meta Graph API.", 200, $res['duration_ms'] ?? null);
    }

    private function publishTemplateToMeta(WhatsappTemplate $template, WhatsappChannel $channel, $metaConfig): JsonResponse
    {
        $res = $this->meta->createTemplate(
            $channel,
            $template->name,
            $template->category,
            $template->language,
            $template->components_json,
            $metaConfig
        );

        if (!$res['success']) {
            return ApiResponse::fromWrapperResult($res);
        }

        $template->update([
            'meta_template_id' => $res['data']['id'] ?? null,
            'status' => $res['data']['status'] ?? 'PENDING',
            'last_synced_at' => now(),
        ]);

        return ApiResponse::ok(
            $template->fresh(),
            "Plantilla '{$template->name}' publicada a Meta correctamente (Estado: {$template->status}).",
            201,
            $res['duration_ms'] ?? null
        );
    }

    private function buildMetaComponents(array $input): array
    {
        $components = [];

        if (!empty($input['header_text'])) {
            $components[] = [
                'type' => 'HEADER',
                'format' => 'TEXT',
                'text' => trim($input['header_text']),
            ];
        }

        $body = [
            'type' => 'BODY',
            'text' => trim($input['body_text']),
        ];

        // Si el body contiene variables {{1}}, {{2}}, agregar ejemplos obligatorios para Meta
        preg_match_all('/\{\{\d+\}\}/', $body['text'], $matches);
        $varCount = count(array_unique($matches[0] ?? []));
        if ($varCount > 0) {
            $examples = $input['body_examples'] ?? [];
            $filled = [];
            for ($i = 0; $i < $varCount; $i++) {
                $filled[] = !empty($examples[$i]) ? (string) $examples[$i] : ('Ejemplo ' . ($i + 1));
            }
            $body['example'] = ['body_text' => [$filled]];
        }
        $components[] = $body;

        if (!empty($input['footer_text'])) {
            $components[] = [
                'type' => 'FOOTER',
                'text' => trim($input['footer_text']),
            ];
        }

        if (!empty($input['buttons']) && is_array($input['buttons'])) {
            $btns = [];
            foreach ($input['buttons'] as $btn) {
                $type = strtoupper($btn['type'] ?? 'QUICK_REPLY');
                if ($type === 'URL' && !empty($btn['url'])) {
                    $btns[] = ['type' => 'URL', 'text' => $btn['text'], 'url' => $btn['url']];
                } elseif (!empty($btn['text'])) {
                    $btns[] = ['type' => 'QUICK_REPLY', 'text' => $btn['text']];
                }
            }
            if (!empty($btns)) {
                $components[] = ['type' => 'BUTTONS', 'buttons' => $btns];
            }
        }

        return $components;
    }
}
