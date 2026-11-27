<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Boîte de réception interne : une alerte n'est matérialisée qu'une fois par
 * destinataire et par clé de déduplication, et les préférences in_app sont
 * lues avant toute écriture. Aucun canal externe n'est contacté.
 */
final class NotificationService
{
    public const TYPES = [
        'order_ready', 'order_late', 'stock_low', 'stock_out', 'cash_close', 'sync_error',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{created: int, recipients: int}
     */
    public function emit(
        int $tenantId,
        ?int $establishmentId,
        string $type,
        string $title,
        string $body,
        array $payload = [],
        ?string $dedupeKey = null,
        ?int $userId = null,
    ): array {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Type de notification inconnu.');
        }

        $recipients = $userId === null
            ? $this->recipients($tenantId, $establishmentId)
            : [$userId];

        if ($recipients === []) {
            return ['created' => 0, 'recipients' => 0];
        }

        $disabled = DB::table('notification_preferences')
            ->where('tenant_id', $tenantId)
            ->where('type', $type)
            ->where('channel', 'in_app')
            ->where('enabled', false)
            ->whereIn('user_id', $recipients)
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $now = now();
        $created = 0;

        foreach ($recipients as $recipientId) {
            if (in_array($recipientId, $disabled, true)) {
                continue;
            }

            $created += DB::table('notifications')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'user_id' => $recipientId,
                'type' => $type,
                'title' => mb_substr($title, 0, 160),
                'body' => $body,
                'payload' => $payload === [] ? null : json_encode($payload, JSON_THROW_ON_ERROR),
                'dedupe_key' => $dedupeKey === null ? null : mb_substr($dedupeKey.':'.$recipientId, 0, 120),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($created > 0) {
            $this->audit->log(
                'notification.emitted',
                null,
                [],
                ['type' => $type, 'created' => $created],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'dedupe_key' => $dedupeKey,
                    'payload' => $payload,
                ],
                sprintf('Notification %s émise vers %d destinataire(s).', $type, $created),
            );
        }

        return ['created' => $created, 'recipients' => count($recipients)];
    }

    /**
     * @return array<int, int>
     */
    private function recipients(int $tenantId, ?int $establishmentId): array
    {
        return DB::table('tenant_users')
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->where('tenant_users.tenant_id', $tenantId)
            ->where('tenant_users.status', 'active')
            ->where('users.status', 'active')
            ->when($establishmentId !== null, function ($query) use ($tenantId, $establishmentId): void {
                $query->where(function ($query) use ($tenantId, $establishmentId): void {
                    $query->where('tenant_users.is_owner', true)
                        ->orWhereExists(function ($subQuery) use ($tenantId, $establishmentId): void {
                            $subQuery->select(DB::raw(1))
                                ->from('user_establishment_roles')
                                ->whereColumn('user_establishment_roles.user_id', 'tenant_users.user_id')
                                ->where('user_establishment_roles.tenant_id', $tenantId)
                                ->where('user_establishment_roles.establishment_id', $establishmentId);
                        });
                });
            })
            ->orderBy('tenant_users.user_id')
            ->pluck('tenant_users.user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return array<string, bool>
     */
    public function preferences(int $tenantId, int $userId): array
    {
        $stored = DB::table('notification_preferences')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('channel', 'in_app')
            ->pluck('enabled', 'type')
            ->all();

        $preferences = [];

        foreach (self::TYPES as $type) {
            $preferences[$type] = ! array_key_exists($type, $stored) || (bool) $stored[$type];
        }

        return $preferences;
    }

    /**
     * @param  array<string, bool>  $values
     */
    public function updatePreferences(int $tenantId, int $userId, array $values): void
    {
        $now = now();

        foreach ($values as $type => $enabled) {
            if (! in_array($type, self::TYPES, true)) {
                throw new InvalidArgumentException('Type de notification inconnu.');
            }

            $scope = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'type' => $type,
                'channel' => 'in_app',
            ];
            $preference = DB::table('notification_preferences')->where($scope)->first();

            if ($preference === null) {
                DB::table('notification_preferences')->insert($scope + [
                    'enabled' => $enabled,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                continue;
            }

            DB::table('notification_preferences')
                ->where('id', $preference->id)
                ->update([
                    'enabled' => $enabled,
                    'updated_at' => $now,
                ]);
        }

        $this->audit->log(
            'notification.preferences_updated',
            null,
            [],
            ['types' => array_keys($values)],
            ['tenant_id' => $tenantId, 'user_id' => $userId, 'values' => $values],
            'Préférences de notification mises à jour.',
        );
    }
}
