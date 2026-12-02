<?php

declare(strict_types=1);

namespace App\Support\Service;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alertes opérationnelles dérivées d'états observeables et jamais d'une donnée
 * simulée. Chaque alerte passe par NotificationService, qui applique les
 * préférences et la déduplication.
 */
final class AlertService
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function orderReady(int $tenantId, int $establishmentId, int $orderId, string $orderNumber): void
    {
        $this->notifications->emit(
            $tenantId,
            $establishmentId,
            'order_ready',
            'Commande prête',
            sprintf('La commande %s est prête à être servie.', $orderNumber),
            ['order_id' => $orderId, 'order_number' => $orderNumber],
            'order-ready:'.$orderId,
        );
    }

    public function syncError(int $tenantId, ?int $establishmentId, int $userId, string $idempotencyKey, string $reason): void
    {
        $this->notifications->emit(
            $tenantId,
            $establishmentId,
            'sync_error',
            'Synchronisation en conflit',
            $reason,
            ['idempotency_key' => $idempotencyKey],
            'sync-error:'.$idempotencyKey,
            $userId,
        );
    }

    /**
     * @return array{order_late: int, stock_low: int, stock_out: int, cash_close: int}
     */
    public function scan(int $tenantId, int $establishmentId): array
    {
        return [
            'order_late' => $this->scanLateOrders($tenantId, $establishmentId),
            'stock_low' => $this->scanStock($tenantId, $establishmentId, false),
            'stock_out' => $this->scanStock($tenantId, $establishmentId, true),
            'cash_close' => $this->scanCashSessions($tenantId, $establishmentId),
        ];
    }

    private function scanLateOrders(int $tenantId, int $establishmentId): int
    {
        $threshold = now()->subMinutes((int) config('resto.alerts.late_order_minutes', 20));
        $orders = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->whereIn('status', ['sent', 'preparing'])
            ->where(function ($query) use ($threshold): void {
                $query->where('created_at', '<', $threshold)
                    ->orWhere(function ($query) use ($threshold): void {
                        $query->whereNotNull('placed_at')->where('placed_at', '<', $threshold);
                    });
            })
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'number', 'created_at']);

        $created = 0;

        foreach ($orders as $order) {
            $created += $this->notifications->emit(
                $tenantId,
                $establishmentId,
                'order_late',
                'Commande en retard',
                sprintf('La commande %s dépasse le délai de préparation.', $order->number),
                ['order_id' => (int) $order->id, 'order_number' => $order->number],
                'order-late:'.now()->toDateString().':'.$order->id,
            )['created'];
        }

        return $created;
    }

    private function scanStock(int $tenantId, int $establishmentId, bool $onlyOut): int
    {
        $threshold = (float) config('resto.alerts.low_stock_threshold', 5);
        $levels = DB::table('stock_levels')
            ->join('products', 'products.id', '=', 'stock_levels.product_id')
            ->where('stock_levels.tenant_id', $tenantId)
            ->where('stock_levels.establishment_id', $establishmentId)
            ->where('products.tenant_id', $tenantId)
            ->where('products.is_active', true)
            ->where('products.track_stock', true)
            ->when($onlyOut, function ($query): void {
                $query->whereColumn('stock_levels.quantity', '<=', 'stock_levels.reserved_quantity');
            }, function ($query) use ($threshold): void {
                $query->whereRaw('stock_levels.quantity - stock_levels.reserved_quantity > 0')
                    ->whereRaw('stock_levels.quantity - stock_levels.reserved_quantity <= CAST(? AS DECIMAL(14,3))', [$threshold]);
            })
            ->orderBy('stock_levels.id')
            ->limit(50)
            ->get([
                'stock_levels.id as level_id',
                'stock_levels.product_id',
                'stock_levels.variant_id',
                'products.name',
                DB::raw('stock_levels.quantity - stock_levels.reserved_quantity as available_quantity'),
            ]);

        $created = 0;

        foreach ($levels as $level) {
            $type = $onlyOut ? 'stock_out' : 'stock_low';

            $created += $this->notifications->emit(
                $tenantId,
                $establishmentId,
                $type,
                $onlyOut ? 'Rupture de stock' : 'Stock faible',
                sprintf('%s : %s unité(s) disponible(s).', $level->name, number_format((float) $level->available_quantity, 3, ',', ' ')),
                [
                    'product_id' => (int) $level->product_id,
                    'variant_id' => $level->variant_id === null ? null : (int) $level->variant_id,
                ],
                $type.':'.now()->toDateString().':'.$level->level_id,
            )['created'];
        }

        return $created;
    }

    private function scanCashSessions(int $tenantId, int $establishmentId): int
    {
        $threshold = Carbon::now()->subHours((int) config('resto.alerts.cash_close_after_hours', 12));
        $sessions = DB::table('cash_sessions')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('status', 'open')
            ->where('opened_at', '<', $threshold)
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'reference']);

        $created = 0;

        foreach ($sessions as $session) {
            $created += $this->notifications->emit(
                $tenantId,
                $establishmentId,
                'cash_close',
                'Session caisse à clôturer',
                sprintf('La session %s est ouverte depuis trop longtemps.', $session->reference),
                ['cash_session_id' => (int) $session->id, 'reference' => $session->reference],
                'cash-close:'.$session->id,
            )['created'];
        }

        return $created;
    }
}
