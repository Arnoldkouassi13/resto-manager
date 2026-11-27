<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final class AuditLogger
{
    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     * @param  array<string, mixed>  $metadata
     */
    public function log(
        string $action,
        ?Model $subject = null,
        array $oldValues = [],
        array $newValues = [],
        array $metadata = [],
        ?string $description = null,
    ): AuditLog {
        $request = app()->bound('request') ? request() : null;
        $user = Auth::user();
        $context = app(TenantContext::class);

        $tenantId = $context->tenantId();

        if ($tenantId === null && $subject !== null && isset($subject->tenant_id)) {
            $tenantId = (int) $subject->tenant_id;
        }

        $requestId = $request?->header('X-Request-ID');

        if (! is_string($requestId) || ! Str::isUuid($requestId)) {
            $requestId = (string) Str::uuid();
        }

        return AuditLog::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $user?->getKey(),
            'actor_name' => $user?->name,
            'action' => $action,
            'description' => $description,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'old_values' => $oldValues ?: null,
            'new_values' => $newValues ?: null,
            'metadata' => $metadata ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'request_id' => $requestId,
            'created_at' => now(),
        ]);
    }
}
