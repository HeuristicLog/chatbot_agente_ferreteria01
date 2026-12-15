<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\Tag;
use App\Models\UserFavorite;
use App\Models\UserItemOrder;
use App\Models\WhatsappChannel;
use App\Models\WhatsappConversation;
use App\Models\WhatsappTemplate;
use App\Services\AuditService;
use App\Services\LexoRankService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Favoritos independientes por usuario (`user_favorites`) y
 * Ordenamiento LexoRank polimórfico sin colisiones (`user_item_orders`).
 */
class FavoriteOrderController extends Controller
{
    public function __construct(private readonly LexoRankService $lexo)
    {
    }

    /**
     * Marca o desmarca un favorito EXCLUSIVO del usuario autenticado.
     */
    public function toggleFavorite(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'favorable_type' => ['required', 'in:conversation,template,channel'],
            'favorable_id' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Datos inválidos para favorito.', 422, null, null, null, $validator->errors());
        }

        $user = $request->user();
        $type = $request->input('favorable_type');
        $targetId = $request->integer('favorable_id');

        $existing = UserFavorite::where('user_id', $user->id)
            ->where('favorable_type', $type)
            ->where('favorable_id', $targetId)
            ->first();

        if ($existing) {
            $existing->delete();
            AuditService::record($user->company_id, $user->id, 'favorite.removed', $type, $targetId, ['favorite_id' => $existing->id], null, $request);
            return ApiResponse::ok(['is_favorite' => false], 'Removido de tus favoritos.');
        }

        $firstRank = UserFavorite::where('user_id', $user->id)
            ->where('favorable_type', $type)
            ->min('lexo_rank');

        $fav = UserFavorite::create([
            'company_id' => $user->company_id,
            'user_id' => $user->id,
            'favorable_type' => $type,
            'favorable_id' => $targetId,
            'lexo_rank' => $firstRank ? $this->lexo->before($firstRank) : $this->lexo->initial(),
            'pinned_at' => now(),
        ]);

        AuditService::record($user->company_id, $user->id, 'favorite.pinned', $type, $targetId, null, ['lexo_rank' => $fav->lexo_rank], $request);

        return ApiResponse::ok(['is_favorite' => true, 'favorite' => $fav], 'Fijado en tus favoritos personales.', 201);
    }

    /**
     * Reordena cualquier entidad (conversation | template | tag | channel) en O(1) usando LexoRank,
     * con soporte de orden personal por usuario o global por empresa y rebalanceo automático.
     */
    public function reorder(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'orderable_type' => ['required', 'in:conversation,template,tag,channel'],
            'orderable_id' => ['required', 'integer'],
            'prev_rank' => ['nullable', 'string', 'max:64'],
            'next_rank' => ['nullable', 'string', 'max:64'],
            'group_key' => ['nullable', 'string', 'max:64'],
            'scope' => ['nullable', 'in:user,company'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'validation', 'Parámetros de ordenamiento LexoRank inválidos.', 422, null, null, null, $validator->errors());
        }

        $user = $request->user();
        $type = $request->input('orderable_type');
        $targetId = $request->integer('orderable_id');
        $groupKey = $request->input('group_key', 'default');
        $scope = $request->input('scope', 'user');
        $ownerUserId = $scope === 'company' ? null : $user->id;

        $newRank = $this->lexo->between(
            $request->input('prev_rank'),
            $request->input('next_rank')
        );

        $rebalanced = false;

        DB::transaction(function () use ($user, $ownerUserId, $type, $targetId, $groupKey, &$newRank, &$rebalanced) {
            $order = UserItemOrder::where('company_id', $user->company_id)
                ->when($ownerUserId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $ownerUserId))
                ->where('orderable_type', $type)
                ->where('orderable_id', $targetId)
                ->where('group_key', $groupKey)
                ->first();

            if ($order) {
                $order->update(['lexo_rank' => $newRank]);
            } else {
                UserItemOrder::create([
                    'company_id' => $user->company_id,
                    'user_id' => $ownerUserId,
                    'orderable_type' => $type,
                    'orderable_id' => $targetId,
                    'group_key' => $groupKey,
                    'lexo_rank' => $newRank,
                ]);
            }

            // Si es orden global de empresa, sincronizar también la columna lexo_rank de la tabla base
            if ($ownerUserId === null) {
                match ($type) {
                    'conversation' => WhatsappConversation::where('company_id', $user->company_id)->where('id', $targetId)->update(['lexo_rank' => $newRank]),
                    'template' => WhatsappTemplate::where('company_id', $user->company_id)->where('id', $targetId)->update(['lexo_rank' => $newRank]),
                    'tag' => Tag::where('company_id', $user->company_id)->where('id', $targetId)->update(['lexo_rank' => $newRank]),
                    'channel' => WhatsappChannel::where('company_id', $user->company_id)->where('id', $targetId)->update(['lexo_rank' => $newRank]),
                    default => null,
                };
            }

            // Rebalanceo automático si el LexoRank superó la longitud máxima (garantiza 0 colisiones eternas)
            if ($this->lexo->needsRebalance($newRank)) {
                $items = UserItemOrder::where('company_id', $user->company_id)
                    ->when($ownerUserId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $ownerUserId))
                    ->where('orderable_type', $type)
                    ->where('group_key', $groupKey)
                    ->orderBy('lexo_rank')
                    ->get();

                $currentBucket = (int) explode('|', $newRank)[0];
                $freshRanks = $this->lexo->generateBalancedSequence($items->count(), $currentBucket);

                foreach ($items as $idx => $item) {
                    $item->update(['lexo_rank' => $freshRanks[$idx]]);
                    if ($item->orderable_id === $targetId) {
                        $newRank = $freshRanks[$idx];
                    }
                }
                $rebalanced = true;
            }
        });

        AuditService::record(
            $user->company_id,
            $user->id,
            'lexorank.reordered',
            $type,
            $targetId,
            null,
            ['group_key' => $groupKey, 'lexo_rank' => $newRank, 'rebalanced' => $rebalanced],
            $request
        );

        return ApiResponse::ok([
            'orderable_type' => $type,
            'orderable_id' => $targetId,
            'lexo_rank' => $newRank,
            'rebalanced' => $rebalanced,
        ], 'Orden LexoRank actualizado en O(1) sin colisiones.');
    }
}
