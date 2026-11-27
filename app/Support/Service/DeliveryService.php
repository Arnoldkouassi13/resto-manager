<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pilotage des livraisons : préparation de la course, affectation d'un livreur,
 * suivi jusqu'à la remise au client et retour du montant à remettre.
 *
 * La livraison ne valide jamais un paiement : le montant suivi est celui de la
 * commande, à remettre par le livreur, et la vente reste gérée par SaleService.
 */
final class DeliveryService
{
    private const STATUSES = ['to_assign', 'assigned', 'picked_up', 'on_the_way', 'delivered', 'cancelled'];

    /**
     * @var array<string, array<int, string>>
     */
    private const TRANSITIONS = [
        'to_assign' => ['assigned'],
        'assigned' => ['picked_up'],
        'picked_up' => ['on_the_way'],
        'on_the_way' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly OrderService $orders,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{
     *     tenant_id: int,
     *     establishment_id: int,
     *     created_by: int,
     *     order_id: int,
     *     zone_id?: int|null,
     *     driver_employee_id?: int|null,
     *     customer_name?: string|null,
     *     customer_phone?: string|null,
     *     address: string,
     *     notes?: string|null,
     *     expected_at?: string|null
     * }  $payload
     * @return array{delivery_id: int, number: string, status: string}
     */
    public function create(array $payload): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $createdBy = (int) $payload['created_by'];
        $orderId = (int) $payload['order_id'];
        $zoneId = ($payload['zone_id'] ?? null) === null ? null : (int) $payload['zone_id'];
        $driverId = ($payload['driver_employee_id'] ?? null) === null ? null : (int) $payload['driver_employee_id'];

        if ($zoneId !== null) {
            $this->assertActiveZone($tenantId, $establishmentId, $zoneId);
        }

        if ($driverId !== null) {
            $this->assertActiveDriver($tenantId, $establishmentId, $driverId);
        }

        return DB::transaction(function () use (
            $tenantId,
            $establishmentId,
            $createdBy,
            $orderId,
            $zoneId,
            $driverId,
            $payload,
        ): array {
            $order = $this->orderForUpdate($tenantId, $establishmentId, $orderId);

            if ((string) $order->channel !== 'delivery') {
                throw new InvalidArgumentException('Seules les commandes en livraison peuvent être suivies.');
            }

            if (in_array((string) $order->status, ['served', 'cancelled'], true)) {
                throw new RuntimeException('Une commande terminée ne peut plus être livrée.');
            }

            $alreadyTracked = DB::table('deliveries')
                ->where('tenant_id', $tenantId)
                ->where('order_id', $orderId)
                ->exists();

            if ($alreadyTracked) {
                throw new RuntimeException('Cette commande possède déjà une livraison.');
            }

            $status = $driverId === null ? 'to_assign' : 'assigned';
            $now = now();
            $number = $this->documents->nextNumber($tenantId, $establishmentId, 'delivery', 'LIV');

            $deliveryId = (int) DB::table('deliveries')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'order_id' => $orderId,
                'number' => $number,
                'status' => $status,
                'zone_id' => $zoneId,
                'driver_employee_id' => $driverId,
                'customer_name' => $this->nullableText($payload['customer_name'] ?? null, 120),
                'customer_phone' => $this->nullableText($payload['customer_phone'] ?? null, 30),
                'address' => trim((string) $payload['address']),
                'notes' => $this->nullableText($payload['notes'] ?? null, 1000),
                'total_minor' => (int) $order->total_minor,
                'amount_to_remit_minor' => (int) $order->total_minor,
                'currency_code' => (string) $order->currency_code,
                'expected_at' => $this->parseExpectedAt($payload['expected_at'] ?? null),
                'assigned_at' => $driverId === null ? null : $now,
                'created_by' => $createdBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordHistory($tenantId, $deliveryId, null, $status, $createdBy, [
                'order_number' => $order->number,
                'driver_employee_id' => $driverId,
            ]);

            $this->audit->log(
                'delivery.created',
                null,
                [],
                [
                    'delivery_id' => $deliveryId,
                    'number' => $number,
                    'order_id' => $orderId,
                    'status' => $status,
                    'amount_to_remit_minor' => (int) $order->total_minor,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'delivery_id' => $deliveryId,
                ],
                sprintf('Livraison %s créée pour la commande %s.', $number, $order->number),
            );

            return ['delivery_id' => $deliveryId, 'number' => $number, 'status' => $status];
        });
    }

    public function assignDriver(
        int $tenantId,
        int $establishmentId,
        int $deliveryId,
        int $employeeId,
        ?int $userId = null,
    ): void {
        $this->assertActiveDriver($tenantId, $establishmentId, $employeeId);

        DB::transaction(function () use ($tenantId, $establishmentId, $deliveryId, $employeeId, $userId): void {
            $delivery = $this->deliveryForUpdate($tenantId, $establishmentId, $deliveryId);

            if (! in_array((string) $delivery->status, ['to_assign', 'assigned'], true)) {
                throw new RuntimeException('Le livreur ne peut plus être modifié pour cette livraison.');
            }

            $previousDriverId = $delivery->driver_employee_id === null
                ? null
                : (int) $delivery->driver_employee_id;

            DB::table('deliveries')->where('tenant_id', $tenantId)->where('id', $deliveryId)->update([
                'driver_employee_id' => $employeeId,
                'status' => 'assigned',
                'assigned_at' => $delivery->assigned_at ?? now(),
                'updated_at' => now(),
            ]);

            $this->recordHistory($tenantId, $deliveryId, (string) $delivery->status, 'assigned', $userId, [
                'driver_employee_id' => $employeeId,
                'previous_driver_employee_id' => $previousDriverId,
            ]);

            $this->audit->log(
                'delivery.driver_assigned',
                null,
                ['driver_employee_id' => $previousDriverId],
                ['driver_employee_id' => $employeeId],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'delivery_id' => $deliveryId,
                    'order_id' => (int) $delivery->order_id,
                ],
                sprintf('Livreur affecté à la livraison %s.', $delivery->number),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function transition(
        int $tenantId,
        int $establishmentId,
        int $deliveryId,
        string $toStatus,
        ?int $userId = null,
        array $metadata = [],
    ): void {
        if (! in_array($toStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Statut de livraison invalide.');
        }

        if ($toStatus === 'cancelled') {
            $this->cancel($tenantId, $establishmentId, $deliveryId, $userId, (string) ($metadata['reason'] ?? 'Annulation'));

            return;
        }

        DB::transaction(function () use ($tenantId, $establishmentId, $deliveryId, $toStatus, $userId, $metadata): void {
            $delivery = $this->deliveryForUpdate($tenantId, $establishmentId, $deliveryId);
            $fromStatus = (string) $delivery->status;

            if (! in_array($toStatus, self::TRANSITIONS[$fromStatus] ?? [], true)) {
                throw new RuntimeException(sprintf(
                    'Transition de livraison impossible : %s → %s.',
                    $fromStatus,
                    $toStatus,
                ));
            }

            if ($toStatus === 'picked_up') {
                $this->assertReadyForPickup($tenantId, $establishmentId, (int) $delivery->order_id);
            }

            $timestamps = [];

            if ($toStatus === 'picked_up') {
                $timestamps['picked_up_at'] = now();
            }

            if ($toStatus === 'on_the_way') {
                $timestamps['on_the_way_at'] = now();
            }

            if ($toStatus === 'delivered') {
                $timestamps['delivered_at'] = now();
                $this->orders->transition(
                    $tenantId,
                    $establishmentId,
                    (int) $delivery->order_id,
                    'served',
                    $userId,
                    ['delivery_id' => $deliveryId, 'delivery_number' => $delivery->number],
                );
            }

            DB::table('deliveries')->where('tenant_id', $tenantId)->where('id', $deliveryId)->update($timestamps + [
                'status' => $toStatus,
                'updated_at' => now(),
            ]);

            $this->recordHistory($tenantId, $deliveryId, $fromStatus, $toStatus, $userId, $metadata);

            $this->audit->log(
                'delivery.status_changed',
                null,
                ['status' => $fromStatus],
                ['status' => $toStatus],
                $metadata + [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'delivery_id' => $deliveryId,
                    'order_id' => (int) $delivery->order_id,
                    'delivery_number' => $delivery->number,
                ],
                sprintf('Livraison %s : %s → %s.', $delivery->number, $fromStatus, $toStatus),
            );
        });
    }

    public function cancel(
        int $tenantId,
        int $establishmentId,
        int $deliveryId,
        ?int $userId = null,
        string $reason = 'Annulation de la livraison',
    ): void {
        DB::transaction(function () use ($tenantId, $establishmentId, $deliveryId, $userId, $reason): void {
            $delivery = $this->deliveryForUpdate($tenantId, $establishmentId, $deliveryId);
            $fromStatus = (string) $delivery->status;

            if (in_array($fromStatus, ['delivered', 'cancelled'], true)) {
                throw new RuntimeException('Une livraison terminée ne peut plus être annulée.');
            }

            DB::table('deliveries')->where('tenant_id', $tenantId)->where('id', $deliveryId)->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'updated_at' => now(),
            ]);

            $order = $this->orderForUpdate($tenantId, $establishmentId, (int) $delivery->order_id);

            if (! in_array((string) $order->status, ['served', 'cancelled'], true)) {
                $this->orders->cancel($tenantId, $establishmentId, (int) $delivery->order_id, $userId, $reason);
            }

            $this->recordHistory($tenantId, $deliveryId, $fromStatus, 'cancelled', $userId, ['reason' => $reason]);

            $this->audit->log(
                'delivery.cancelled',
                null,
                ['status' => $fromStatus],
                ['status' => 'cancelled', 'reason' => $reason],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'delivery_id' => $deliveryId,
                    'order_id' => (int) $delivery->order_id,
                    'delivery_number' => $delivery->number,
                ],
                sprintf('Livraison %s annulée.', $delivery->number),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordHistory(
        int $tenantId,
        int $deliveryId,
        ?string $fromStatus,
        string $toStatus,
        ?int $userId,
        array $metadata = [],
    ): void {
        DB::table('delivery_status_history')->insert([
            'tenant_id' => $tenantId,
            'delivery_id' => $deliveryId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $userId,
            'changed_at' => now(),
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertReadyForPickup(int $tenantId, int $establishmentId, int $orderId): void
    {
        $order = $this->orderForUpdate($tenantId, $establishmentId, $orderId);

        if (! in_array((string) $order->status, ['ready', 'awaiting_payment'], true)) {
            throw new RuntimeException('La commande doit être prête avant la remise au livreur.');
        }
    }

    private function orderForUpdate(int $tenantId, int $establishmentId, int $orderId): object
    {
        $order = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $orderId)
            ->lockForUpdate()
            ->first();

        if ($order === null) {
            throw new RuntimeException('Commande introuvable dans cet établissement.');
        }

        return $order;
    }

    private function deliveryForUpdate(int $tenantId, int $establishmentId, int $deliveryId): object
    {
        $delivery = DB::table('deliveries')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $deliveryId)
            ->lockForUpdate()
            ->first();

        if ($delivery === null) {
            throw new RuntimeException('Livraison introuvable dans cet établissement.');
        }

        return $delivery;
    }

    private function assertActiveZone(int $tenantId, int $establishmentId, int $zoneId): void
    {
        $exists = DB::table('service_zones')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $zoneId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw new RuntimeException('Zone de livraison introuvable.');
        }
    }

    private function assertActiveDriver(int $tenantId, int $establishmentId, int $employeeId): void
    {
        $exists = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $employeeId)
            ->where('status', 'active')
            ->exists();

        if (! $exists) {
            throw new RuntimeException('Livreur introuvable ou inactif dans cet établissement.');
        }
    }

    private function nullableText(mixed $value, int $maxLength): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return mb_substr(trim((string) $value), 0, $maxLength);
    }

    private function parseExpectedAt(mixed $value): ?string
    {
        if ($value === null || (string) $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)->toDateTimeString();
    }
}
