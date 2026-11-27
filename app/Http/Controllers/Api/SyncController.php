<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\SyncConflictException;
use App\Http\Controllers\Controller;
use App\Support\Service\SyncService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class SyncController extends Controller
{
    public function store(Request $request, TenantContext $context, SyncService $sync): JsonResponse
    {
        $establishment = $context->requireEstablishment();

        if (! $request->user()->hasPermission('sales.create', $establishment)) {
            abort(403, 'Vous n’avez pas la permission de synchroniser une vente.');
        }

        $accessToken = $request->user()->currentAccessToken();

        if ($accessToken instanceof PersonalAccessToken
            && $accessToken->exists
            && ! $accessToken->can('sales.create')) {
            abort(403, 'Le jeton utilisé n’autorise pas la synchronisation des ventes.');
        }

        $payload = $request->validate([
            'uuid' => ['required', 'uuid'],
            'idempotency_key' => ['required', 'string', 'max:80'],
            'client_created_at' => ['required', 'date'],
            'device_uuid' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'],
            'lines.*.variant_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'lines.*.unit_price_minor' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $result = $sync->replaySale(
                $context->requireTenantId(),
                (int) $establishment->getKey(),
                (int) $request->user()->getKey(),
                $payload,
            );
        } catch (SyncConflictException $exception) {
            $sync->recordConflict(
                $context->requireTenantId(),
                (int) $establishment->getKey(),
                (int) $request->user()->getKey(),
                (string) $payload['idempotency_key'],
                $exception->getMessage(),
                $payload,
            );

            return response()->json([
                'message' => $exception->getMessage(),
                'conflicts' => $exception->conflicts,
                'idempotency_key' => $exception->idempotencyKey,
            ], 409);
        }

        return response()->json(['data' => $result], $result['replayed'] ? 200 : 201);
    }
}
