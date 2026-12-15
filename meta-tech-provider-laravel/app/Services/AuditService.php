<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class AuditService
{
    public static function record(
        ?int $companyId,
        ?int $userId,
        string $action,
        ?string $auditableType = null,
        ?int $auditableId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?Request $request = null
    ): void {
        try {
            $req = $request ?: (app()->bound('request') ? request() : null);

            AuditLog::create([
                'uid' => (string) Str::uuid(),
                'company_id' => $companyId,
                'user_id' => $userId,
                'action' => $action,
                'auditable_type' => $auditableType,
                'auditable_id' => $auditableId,
                'old_values' => self::redactSecrets($oldValues),
                'new_values' => self::redactSecrets($newValues),
                'ip_address' => $req?->ip(),
                'user_agent' => mb_substr((string) ($req?->userAgent() ?? ''), 0, 250),
                'occurred_at' => now(),
            ]);
        } catch (Throwable) {
            // Nunca bloquear una operación de negocio si falla el log forense
        }
    }

    private static function redactSecrets(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        foreach (['password', 'access_token', 'app_secret', 'webhook_verify_token', 'pin'] as $secretKey) {
            if (array_key_exists($secretKey, $data)) {
                $data[$secretKey] = '[REDACTED]';
            }
        }
        return $data;
    }
}
