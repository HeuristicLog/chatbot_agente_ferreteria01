<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\Tag;
use App\Models\Taggable;
use App\Services\AuditService;
use App\Services\LexoRankService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Gestión de Etiquetas Globales (empresa) y Personales (por usuario) + Tabla Polimórfica `taggables`.
 */
class TagController extends Controller
{
    public function __construct(private readonly LexoRankService $lexo)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tags = Tag::where('company_id', $user->company_id)
            ->where(function ($q) use ($user) {
                $q->where('scope', 'global')
                    ->orWhere(function ($q2) use ($user) {
                        $q2->where('scope', 'personal')->where('user_id', $user->id);
                    });
            })
            ->orderBy('lexo_rank')
            ->orderBy('id')
            ->get();

        return ApiResponse::ok([
            'global' => $tags->where('scope', 'global')->values(),
            'personal' => $tags->where('scope', 'personal')->values(),
            'all' => $tags,
        ], 'Etiquetas globales y personales cargadas.');
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'scope' => ['required', 'in:global,personal'],
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Revisa los datos de la etiqueta.', 422, null, null, null, $validator->errors());
        }

        $user = $request->user();
        $scope = $request->input('scope');
        $slug = Str::slug($request->input('name'));

        $exists = Tag::where('company_id', $user->company_id)
            ->where('scope', $scope)
            ->when($scope === 'personal', fn ($q) => $q->where('user_id', $user->id))
            ->where('slug', $slug)
            ->exists();

        if ($exists) {
            return ApiResponse::error('TAG_DUPLICATE', 'validation', 'Ya existe una etiqueta con ese nombre en ese ámbito.', 409);
        }

        $lastRank = Tag::where('company_id', $user->company_id)
            ->where('scope', $scope)
            ->max('lexo_rank');

        $tag = Tag::create([
            'company_id' => $user->company_id,
            'scope' => $scope,
            'user_id' => $scope === 'personal' ? $user->id : null,
            'name' => trim($request->input('name')),
            'slug' => $slug,
            'color' => $request->input('color', $scope === 'global' ? '#0D7A6F' : '#EA580C'),
            'description' => $request->input('description'),
            'lexo_rank' => $lastRank ? $this->lexo->after($lastRank) : $this->lexo->initial(),
        ]);

        AuditService::record($user->company_id, $user->id, 'tag.created', 'tag', $tag->id, null, $tag->toArray(), $request);

        return ApiResponse::ok($tag, 'Etiqueta creada correctamente.', 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tag = Tag::where('company_id', $user->company_id)->find($id);
        if (!$tag) {
            return ApiResponse::error('TAG_NOT_FOUND', 'validation', 'Etiqueta no encontrada.', 404);
        }
        if ($tag->scope === 'personal' && $tag->user_id !== $user->id) {
            return ApiResponse::error('FORBIDDEN', 'auth', 'No puedes eliminar etiquetas personales de otro usuario.', 403);
        }

        $old = $tag->toArray();
        $tag->delete();
        AuditService::record($user->company_id, $user->id, 'tag.deleted', 'tag', $id, $old, null, $request);

        return ApiResponse::ok(['deleted_id' => $id], 'Etiqueta eliminada.');
    }

    /**
     * Asocia o quita una etiqueta polimórfica a cualquier entidad (conversation | template | channel).
     */
    public function toggleAttach(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tag_id' => ['required', 'integer'],
            'taggable_type' => ['required', 'in:conversation,template,channel'],
            'taggable_id' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Datos inválidos para etiquetar.', 422, null, null, null, $validator->errors());
        }

        $user = $request->user();
        $tag = Tag::where('company_id', $user->company_id)->find($request->integer('tag_id'));
        if (!$tag || ($tag->scope === 'personal' && $tag->user_id !== $user->id)) {
            return ApiResponse::error('TAG_NOT_FOUND', 'validation', 'Etiqueta no disponible para este usuario.', 404);
        }

        $type = $request->input('taggable_type');
        $targetId = $request->integer('taggable_id');

        $existing = Taggable::where('company_id', $user->company_id)
            ->where('tag_id', $tag->id)
            ->where('taggable_type', $type)
            ->where('taggable_id', $targetId)
            ->first();

        if ($existing) {
            $existing->delete();
            AuditService::record($user->company_id, $user->id, 'tag.detached', $type, $targetId, ['tag_id' => $tag->id], null, $request);
            return ApiResponse::ok(['attached' => false, 'tag_id' => $tag->id], "Etiqueta '{$tag->name}' removida.");
        }

        Taggable::create([
            'company_id' => $user->company_id,
            'tag_id' => $tag->id,
            'taggable_type' => $type,
            'taggable_id' => $targetId,
            'tagged_by_user_id' => $user->id,
            'created_at' => now(),
        ]);

        AuditService::record($user->company_id, $user->id, 'tag.attached', $type, $targetId, null, ['tag_id' => $tag->id, 'tag_name' => $tag->name], $request);

        return ApiResponse::ok(['attached' => true, 'tag' => $tag], "Etiqueta '{$tag->name}' aplicada.");
    }
}
