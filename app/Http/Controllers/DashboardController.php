<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Establishment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TenantUser;
use App\Models\UserEstablishmentRole;
use App\Support\Catalog\AvailabilityService;
use App\Support\Health\SystemHealth;
use App\Support\Service\AlertService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private readonly AlertService $alerts,
        private readonly AvailabilityService $availability,
    ) {}

    public function __invoke(Request $request, TenantContext $context, SystemHealth $health): Response
    {
        $tenant = $context->requireTenant();
        $user = $request->user();
        $timezone = $tenant->effectiveTimezone();

        $establishments = Establishment::query()
            ->orderBy('name')
            ->get();

        $memberCounts = UserEstablishmentRole::query()
            ->selectRaw('establishment_id, count(distinct user_id) as members_count')
            ->groupBy('establishment_id')
            ->pluck('members_count', 'establishment_id');

        $roleCounts = UserEstablishmentRole::query()
            ->selectRaw('establishment_id, count(distinct role_id) as roles_count')
            ->groupBy('establishment_id')
            ->pluck('roles_count', 'establishment_id');

        $recentActivity = AuditLog::query()
            ->where('tenant_id', $tenant->getKey())
            ->latest('id')
            ->limit(8)
            ->get(['id', 'actor_name', 'action', 'description', 'created_at'])
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'actor' => $log->actor_name ?: 'Système',
                'action' => $log->action,
                'description' => $log->description,
                'at' => $log->created_at?->timezone($timezone)->toIso8601String(),
                'at_label' => $log->created_at?->timezone($timezone)->locale('fr')->diffForHumans(),
            ]);

        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $this->alerts->scan($tenantId, $establishmentId);

        $tableCounts = DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $openTickets = DB::table('station_tickets')
            ->join('orders', 'orders.id', '=', 'station_tickets.order_id')
            ->where('station_tickets.tenant_id', $tenantId)
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.establishment_id', $establishmentId)
            ->whereNotIn('station_tickets.status', ['handed', 'cancelled'])
            ->count();

        $stockOutages = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->whereColumn('quantity', '<=', 'reserved_quantity')
            ->count();

        $stockRemaining = DB::table('products')
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.tenant_id', $tenantId)
            ->where('products.is_active', true)
            ->where('products.is_service', false)
            ->where('products.track_stock', true)
            ->whereNull('products.deleted_at')
            ->orderBy('products.name')
            ->limit(12)
            ->get(['products.id', 'products.name', 'units.code as unit_code'])
            ->map(function ($product) use ($tenantId, $establishmentId): array {
                $availability = $this->availability->resolve(
                    $tenantId,
                    $establishmentId,
                    (int) $product->id,
                    null,
                    1.0,
                );

                return [
                    'id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'unit_code' => (string) $product->unit_code,
                    'remaining' => $this->availability->remainingQuantity(
                        $tenantId,
                        $establishmentId,
                        (int) $product->id,
                    ),
                    'is_available' => (bool) $availability['is_available'],
                    'reason' => $availability['reason'],
                ];
            })
            ->all();

        $notificationQuery = DB::table('notifications')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->getKey());

        $unreadNotifications = (clone $notificationQuery)->whereNull('read_at')->count();

        $notifications = (clone $notificationQuery)
            ->orderByDesc('id')
            ->limit(5)
            ->get(['id', 'type', 'title', 'body', 'read_at', 'created_at'])
            ->map(fn ($notification) => [
                'id' => (int) $notification->id,
                'type' => $notification->type,
                'title' => $notification->title,
                'body' => $notification->body,
                'is_read' => $notification->read_at !== null,
                'at_label' => $notification->created_at === null
                    ? null
                    : Carbon::parse($notification->created_at)->timezone($timezone)->locale('fr')->diffForHumans(),
            ])
            ->all();

        return Inertia::render('Dashboard', [
            'greetingName' => Str::before($user->name, ' '),
            'today' => now($timezone)->locale('fr')->isoFormat('dddd D MMMM YYYY'),
            'stats' => [
                'establishments' => $establishments->where('is_active', true)->count(),
                'members' => TenantUser::query()->where('status', 'active')->count(),
                'roles' => Role::query()->count(),
                'permissions' => Permission::query()->count(),
            ],
            'operations' => [
                'tables' => [
                    'total' => (int) $tableCounts->sum(),
                    'free' => (int) ($tableCounts['free'] ?? 0),
                    'occupied' => (int) ($tableCounts->sum() - ($tableCounts['free'] ?? 0)),
                ],
                'open_tickets' => (int) $openTickets,
                'stock_outages' => (int) $stockOutages,
                'stock_remaining' => $stockRemaining,
            ],
            'notifications' => $notifications,
            'unreadNotifications' => (int) $unreadNotifications,
            'establishments' => $establishments->map(fn (Establishment $establishment) => [
                'id' => $establishment->id,
                'name' => $establishment->name,
                'code' => $establishment->code,
                'type' => $establishment->type->value,
                'type_label' => $establishment->type->label(),
                'city' => $establishment->city,
                'is_active' => $establishment->is_active,
                'members_count' => (int) ($memberCounts[$establishment->id] ?? 0),
                'roles_count' => (int) ($roleCounts[$establishment->id] ?? 0),
                'is_current' => $context->establishment()?->is($establishment) ?? false,
            ]),
            'recentActivity' => $recentActivity,
            'health' => $health->snapshot(),
            'can' => [
                'view_establishments' => $user->hasPermission('establishments.view'),
                'manage_establishments' => $user->hasPermission('establishments.manage'),
                'view_users' => $user->hasPermission('users.view'),
                'view_audit' => $user->hasPermission('audit.view'),
                'view_settings' => $user->hasPermission('settings.manage'),
                'manage_printers' => $user->hasPermission('printers.manage'),
                'view_notifications' => $user->hasPermission('notifications.view'),
                'view_stocks' => $user->hasPermission('stocks.view'),
                'manage_stocks' => $user->hasPermission('stocks.adjust'),
            ],
        ]);
    }
}
