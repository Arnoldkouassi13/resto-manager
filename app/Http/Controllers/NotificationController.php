<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Audit\AuditLogger;
use App\Support\Service\AlertService;
use App\Support\Service\NotificationService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly NotificationService $notifications,
        private readonly AlertService $alerts,
    ) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $userId = (int) $request->user()->getKey();

        $this->alerts->scan($tenantId, (int) $context->requireEstablishment()->getKey());

        $rows = DB::table('notifications')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'type', 'title', 'body', 'payload', 'read_at', 'created_at']);

        return Inertia::render('Notifications/Index', [
            'notifications' => $rows->map(fn ($notification): array => [
                'id' => (int) $notification->id,
                'type' => (string) $notification->type,
                'title' => (string) $notification->title,
                'body' => $notification->body === null ? null : (string) $notification->body,
                'payload' => $notification->payload === null
                    ? []
                    : (json_decode((string) $notification->payload, true) ?: []),
                'is_read' => $notification->read_at !== null,
                'at_label' => $notification->created_at === null
                    ? ''
                    : (string) $notification->created_at,
            ])->all(),
            'preferences' => $this->notifications->preferences($tenantId, $userId),
            'unread_count' => (int) DB::table('notifications')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->whereNull('read_at')
                ->count(),
            'types' => NotificationService::TYPES,
        ]);
    }

    public function updatePreferences(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $userId = (int) $request->user()->getKey();

        $values = $request->validate([
            'preferences' => ['required', 'array', 'min:1'],
            'preferences.*' => ['boolean'],
        ])['preferences'];

        $unknownTypes = array_diff(array_keys($values), NotificationService::TYPES);

        if ($unknownTypes !== []) {
            throw ValidationException::withMessages([
                'preferences' => 'Type de notification inconnu.',
            ]);
        }

        $this->notifications->updatePreferences($tenantId, $userId, $values);

        return back()->with('success', 'Préférences de notification enregistrées.');
    }

    public function markRead(Request $request, TenantContext $context, int $notification): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $userId = $request->user()->getKey();

        $existing = DB::table('notifications')
            ->where('id', $notification)
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->first();

        if ($existing === null) {
            abort(404);
        }

        if ($existing->read_at === null) {
            $readAt = now();

            DB::table('notifications')
                ->where('id', $notification)
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->update(['read_at' => $readAt]);

            $this->audit->log(
                'notification.read',
                null,
                ['read_at' => null],
                ['read_at' => $readAt->toIso8601String()],
                [
                    'notification_id' => $notification,
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                ],
                'Notification marquée comme lue.',
            );
        }

        return back()->with('success', 'Notification marquée comme lue.');
    }
}
