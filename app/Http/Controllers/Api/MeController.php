<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        $tenants = $user->tenants()
            ->wherePivot('status', 'active')
            ->get()
            ->map(fn (Tenant $tenant) => [
                'id' => $tenant->getKey(),
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status->value,
                'plan_code' => $tenant->plan_code,
                'is_owner' => (bool) $tenant->pivot->is_owner,
            ]);

        return response()->json([
            'data' => [
                'user' => [
                    'id' => $user->getKey(),
                    'name' => $user->name,
                    'email' => $user->email,
                    'locale' => $user->locale,
                    'is_platform_admin' => $user->isPlatformAdmin(),
                ],
                'tenants' => $tenants,
            ],
        ]);
    }
}
