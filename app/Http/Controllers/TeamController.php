<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\TenantUser;
use App\Models\UserEstablishmentRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function index(Request $request, TenantContext $context): Response
    {
        $context->requireTenant();
        $search = trim((string) $request->string('q'));

        $members = TenantUser::query()
            ->select('tenant_users.*')
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->with([
                'user.establishmentRoles.role',
                'user.establishmentRoles.establishment',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('users.name', 'like', "%{$search}%")
                        ->orWhere('users.email', 'like', "%{$search}%");
                });
            })
            ->orderBy('users.name')
            ->paginate(20)
            ->withQueryString()
            ->through(function (TenantUser $membership) {
                $assignments = $membership->user->establishmentRoles
                    ->map(fn (UserEstablishmentRole $assignment) => [
                        'establishment_id' => $assignment->establishment_id,
                        'establishment' => $assignment->establishment?->name,
                        'role' => $assignment->role?->name,
                        'role_slug' => $assignment->role?->slug,
                    ])
                    ->values();

                return [
                    'id' => $membership->id,
                    'user_id' => $membership->user_id,
                    'name' => $membership->user->name,
                    'email' => $membership->user->email,
                    'initials' => $membership->user->initials,
                    'status' => $membership->status->value,
                    'is_owner' => $membership->is_owner,
                    'joined_at' => $membership->joined_at?->toIso8601String(),
                    'last_login_at' => $membership->user->last_login_at?->toIso8601String(),
                    'assignments' => $assignments,
                ];
            });

        $roles = Role::query()
            ->withCount('permissions')
            ->orderByDesc('level')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role) => [
                'id' => $role->id,
                'name' => $role->name,
                'slug' => $role->slug,
                'description' => $role->description,
                'level' => $role->level,
                'permissions_count' => $role->permissions_count,
                'is_system' => $role->is_system,
            ]);

        return Inertia::render('Team/Index', [
            'members' => $members,
            'roles' => $roles,
            'filters' => ['q' => $search],
            'summary' => [
                'members' => TenantUser::query()->where('status', 'active')->count(),
                'assignments' => UserEstablishmentRole::query()->count(),
                'roles' => $roles->count(),
            ],
            'canManage' => $request->user()->hasPermission('users.manage'),
        ]);
    }
}
