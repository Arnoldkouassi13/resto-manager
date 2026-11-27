<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Establishment;
use App\Models\UserEstablishmentRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EstablishmentController extends Controller
{
    public function index(Request $request, TenantContext $context): Response
    {
        $tenant = $context->requireTenant();
        $current = $context->establishment();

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

        return Inertia::render('Establishments/Index', [
            'establishments' => $establishments->map(fn (Establishment $establishment) => [
                'id' => $establishment->id,
                'name' => $establishment->name,
                'slug' => $establishment->slug,
                'code' => $establishment->code,
                'type' => $establishment->type->value,
                'type_label' => $establishment->type->label(),
                'address' => $establishment->address,
                'city' => $establishment->city,
                'phone' => $establishment->phone,
                'email' => $establishment->email,
                'timezone' => $establishment->effectiveTimezone(),
                'currency' => $establishment->effectiveCurrency(),
                'is_active' => $establishment->is_active,
                'opened_at' => $establishment->opened_at?->toIso8601String(),
                'members_count' => (int) ($memberCounts[$establishment->id] ?? 0),
                'roles_count' => (int) ($roleCounts[$establishment->id] ?? 0),
                'is_current' => $current?->is($establishment) ?? false,
            ]),
            'summary' => [
                'total' => $establishments->count(),
                'active' => $establishments->where('is_active', true)->count(),
                'inactive' => $establishments->where('is_active', false)->count(),
                'plan_limit' => $tenant->plan()['max_establishments'] ?? 1,
                'plan_label' => $tenant->plan()['label'] ?? $tenant->plan_code,
            ],
            'canManage' => $request->user()->hasPermission('establishments.manage'),
        ]);
    }
}
