<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\CashSessionService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class CashController extends Controller
{
    public function __construct(private readonly CashSessionService $cashSessions) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();
        $session = $this->cashSessions->findOpen($tenantId, $establishmentId);

        $movements = $session === null
            ? collect()
            : DB::table('cash_movements')
                ->where('tenant_id', $tenantId)
                ->where('cash_session_id', $session->id)
                ->orderByDesc('id')
                ->limit(40)
                ->get()
                ->map(fn ($movement) => [
                    'id' => (int) $movement->id,
                    'type' => (string) $movement->type,
                    'amount_minor' => (int) $movement->amount_minor,
                    'reason' => (string) $movement->reason,
                    'created_at' => $movement->created_at,
                ]);

        $totals = DB::table('payments')
            ->join('sales', function ($join) use ($establishmentId): void {
                $join->on('sales.id', '=', 'payments.sale_id')
                    ->on('sales.tenant_id', '=', 'payments.tenant_id')
                    ->where('sales.establishment_id', $establishmentId);
            })
            ->where('payments.tenant_id', $tenantId)
            ->where('payments.method', 'cash')
            ->where('payments.status', 'confirmed')
            ->selectRaw('COALESCE(SUM(payments.amount_minor), 0) as total')
            ->first();

        return Inertia::render('Cash/Index', [
            'session' => $session === null ? null : [
                'id' => (int) $session->id,
                'reference' => (string) $session->reference,
                'opening_balance_minor' => (int) $session->opening_balance_minor,
                'theoretical_balance_minor' => (int) $session->theoretical_balance_minor,
                'opened_at' => $session->opened_at,
                'opened_by' => (int) $session->opened_by,
            ],
            'movements' => $movements->all(),
            'confirmedCashMinor' => (int) ($totals->total ?? 0),
            'currencyCode' => (string) $establishment->effectiveCurrency(),
            'can' => [
                'open' => $request->user()->hasPermission('cash.open', $establishment),
                'close' => $request->user()->hasPermission('cash.close', $establishment),
            ],
        ]);
    }

    public function open(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $data = $request->validate([
            'opening_balance_minor' => ['required', 'integer', 'min:0'],
        ]);

        try {
            $this->cashSessions->open(
                $tenantId,
                (int) $establishment->getKey(),
                (int) $request->user()->getKey(),
                (int) $data['opening_balance_minor'],
                (string) $establishment->effectiveCurrency(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'opening_balance_minor');
        }

        return back()->with('success', 'Session de caisse ouverte.');
    }

    public function close(Request $request, TenantContext $context, int $session): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $exists = DB::table('cash_sessions')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $session)
            ->exists();

        if (! $exists) {
            abort(404);
        }

        $data = $request->validate([
            'counted_balance_minor' => ['required', 'integer', 'min:0'],
        ]);

        try {
            $this->cashSessions->close(
                $tenantId,
                $establishmentId,
                $session,
                (int) $data['counted_balance_minor'],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'counted_balance_minor');
        }

        return back()->with('success', 'Session de caisse clôturée.');
    }

    private function throwServiceError(Throwable $exception, string $field): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        throw $exception;
    }
}
