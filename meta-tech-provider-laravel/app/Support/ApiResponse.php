<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/**
 * Wrapper universal de respuestas API.
 * Garantiza que ningún error ni respuesta salga sin estructura clara,
 * origen del error (meta, meta_timeout, network, ssl, auth, validation, server)
 * y recomendación accionable.
 */
class ApiResponse
{
    public static function ok(
        mixed $data = null,
        string $message = 'Operación completada correctamente.',
        int $httpCode = 200,
        ?int $durationMs = null
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'status' => 'ok',
            'http_code' => $httpCode,
            'error_code' => null,
            'source' => 'server',
            'message' => $message,
            'action_hint' => null,
            'meta_raw_code' => null,
            'duration_ms' => $durationMs,
            'data' => $data,
        ], $httpCode);
    }

    public static function error(
        string $errorCode,
        string $source,
        string $message,
        int $httpCode = 400,
        ?string $actionHint = null,
        ?string $metaRawCode = null,
        ?int $durationMs = null,
        mixed $errors = null
    ): JsonResponse {
        return response()->json([
            'success' => false,
            'status' => 'error',
            'http_code' => $httpCode,
            'error_code' => $errorCode,
            'source' => $source,
            'message' => $message,
            'action_hint' => $actionHint,
            'meta_raw_code' => $metaRawCode,
            'duration_ms' => $durationMs,
            'errors' => $errors,
            'data' => null,
        ], $httpCode);
    }

    public static function fromWrapperResult(array $result): JsonResponse
    {
        if ($result['success'] ?? false) {
            return self::ok(
                $result['data'] ?? null,
                $result['message'] ?? 'Operación completada con Meta.',
                $result['http_code'] ?? 200,
                $result['duration_ms'] ?? null
            );
        }

        return self::error(
            $result['error_code'] ?? 'META_UNKNOWN_ERROR',
            $result['source'] ?? 'meta',
            $result['message'] ?? 'Error inesperado al comunicar con Meta.',
            $result['http_code'] ?? 502,
            $result['action_hint'] ?? null,
            $result['meta_raw_code'] ?? null,
            $result['duration_ms'] ?? null,
            $result['errors'] ?? null
        );
    }
}
