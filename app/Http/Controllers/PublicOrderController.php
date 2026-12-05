<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ProductUnavailableException;
use App\Support\Ordering\PublicOrderingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;

/**
 * Commande client publique : QR de table, borne tactile et à emporter.
 *
 * Aucune donnée n’est lue via les modèles tenant : l’établissement est résolu
 * par son UUID public, puis tous les accès restent filtrés par tenant.
 */
final class PublicOrderController extends Controller
{
    public function __construct(
        private readonly PublicOrderingService $ordering,
    ) {}

    public function show(Request $request, string $establishment): Response
    {
        return $this->renderOrder($request, $establishment, false);
    }

    /**
     * Borne tactile du comptoir : plein écran, sans QR de table.
     */
    public function kiosk(Request $request, string $establishment): Response
    {
        return $this->renderOrder($request, $establishment, true);
    }

    private function renderOrder(Request $request, string $establishment, bool $kiosk): Response
    {
        $context = $this->resolveEstablishment($establishment);
        $settings = $context['settings'];

        if (! $settings['is_enabled']) {
            return $this->unavailable($context, 'La commande en ligne est momentanément fermée.');
        }

        if ($kiosk && ! $settings['counter_ordering_enabled']) {
            return $this->unavailable($context, 'La borne de commande est désactivée.');
        }

        $tableToken = $kiosk ? '' : trim((string) $request->query('table', ''));
        $table = null;

        if ($tableToken !== '') {
            if (! $settings['table_ordering_enabled']) {
                return $this->unavailable($context, 'La commande depuis la table est désactivée.');
            }

            $table = $this->ordering->tableByToken(
                $context['tenant_id'],
                $context['id'],
                $tableToken,
            );

            if ($table === null) {
                abort(404);
            }
        }

        $channels = $this->channels($settings, $table !== null);

        if ($channels === []) {
            return $this->unavailable($context, 'Aucun canal de commande n’est disponible pour le moment.');
        }

        if ($table !== null) {
            $table['token'] = $tableToken;
        }

        $menu = $this->ordering->menuFor(
            $context['tenant_id'],
            $context['id'],
            $context['currency_code'],
        );

        $props = [
            'establishment' => [
                'uuid' => $context['uuid'],
                'name' => $context['name'],
                'address' => $context['address'],
                'city' => $context['city'],
                'phone' => $context['phone'],
                'currency_code' => $context['currency_code'],
            ],
            'settings' => $settings,
            'table' => $table,
            'channels' => $channels,
            'menu' => $menu,
            'onlinePaymentReady' => (bool) config('resto.public_ordering.online_payment_ready', false),
            'submitUrl' => route('public.order.store', ['establishment' => $context['uuid']]),
        ];

        if (! $kiosk) {
            return Inertia::render('Public/Order', $props);
        }

        $orderRequest = null;
        $confirmationToken = trim((string) $request->query('confirmation', ''));

        if ($confirmationToken !== '') {
            $orderRequest = $this->ordering->findRequestByToken(
                $context['tenant_id'],
                $context['id'],
                $confirmationToken,
            );

            if ($orderRequest === null) {
                abort(404);
            }
        }

        return Inertia::render('Public/Kiosk', [
            ...$props,
            'kioskUrl' => route('public.order.kiosk', ['establishment' => $context['uuid']]),
            'orderRequest' => $orderRequest,
            'autoReturnSeconds' => 30,
        ]);
    }

    public function store(Request $request, string $establishment): RedirectResponse
    {
        $context = $this->resolveEstablishment($establishment);

        if (! $context['settings']['is_enabled']) {
            abort(403);
        }

        $data = $request->validate([
            'channel' => ['required', Rule::in(['dine_in', 'takeaway'])],
            'source' => ['nullable', Rule::in(['qr', 'kiosk', 'web'])],
            'table_token' => ['nullable', 'string', 'max:64'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'payment_method' => ['required', Rule::in(['counter', 'online'])],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.variant_id' => ['nullable', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:50'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $tableToken = trim((string) ($data['table_token'] ?? ''));
        $tableId = null;

        if ($tableToken !== '') {
            if ($data['channel'] !== 'dine_in') {
                throw ValidationException::withMessages([
                    'channel' => 'Un QR de table ne peut servir qu’à une commande sur place.',
                ]);
            }

            $table = $this->ordering->tableByToken(
                $context['tenant_id'],
                $context['id'],
                $tableToken,
            );

            if ($table === null) {
                throw ValidationException::withMessages([
                    'table_token' => 'Ce QR de table n’est plus valide. Demandez de l’aide au personnel.',
                ]);
            }

            $tableId = $table['id'];
        }

        try {
            $created = $this->ordering->createRequest([
                'tenant_id' => $context['tenant_id'],
                'establishment_id' => $context['id'],
                'channel' => (string) $data['channel'],
                'source' => $data['source'] ?? ($tableId === null ? 'web' : 'qr'),
                'table_id' => $tableId,
                'customer_name' => $data['customer_name'] ?? null,
                'customer_phone' => $data['customer_phone'] ?? null,
                'notes' => $data['notes'] ?? null,
                'payment_method' => (string) $data['payment_method'],
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'currency_code' => $context['currency_code'],
                'items' => array_values(array_map(fn (array $item): array => [
                    'product_id' => (int) $item['product_id'],
                    'variant_id' => ($item['variant_id'] ?? null) === null ? null : (int) $item['variant_id'],
                    'quantity' => (float) $item['quantity'],
                    'notes' => $item['notes'] ?? null,
                ], $data['items'])),
            ]);
        } catch (ProductUnavailableException|InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'items' => $exception->getMessage(),
            ]);
        }

        $redirect = ($data['source'] ?? null) === 'kiosk'
            ? redirect()->route('public.order.kiosk', [
                'establishment' => $context['uuid'],
                'confirmation' => $created['token'],
            ])
            : redirect()->route('public.order.confirmation', [
                'establishment' => $context['uuid'],
                'token' => $created['token'],
            ]);

        return $redirect->with('success', 'Votre demande a bien été transmise au restaurant.');
    }

    public function confirmation(string $establishment, string $token): Response
    {
        $context = $this->resolveEstablishment($establishment);

        $orderRequest = $this->ordering->findRequestByToken(
            $context['tenant_id'],
            $context['id'],
            $token,
        );

        if ($orderRequest === null) {
            abort(404);
        }

        return Inertia::render('Public/OrderConfirmation', [
            'establishment' => [
                'uuid' => $context['uuid'],
                'name' => $context['name'],
                'phone' => $context['phone'],
                'currency_code' => $context['currency_code'],
            ],
            'orderRequest' => $orderRequest,
            'menuUrl' => route('public.order.show', ['establishment' => $context['uuid']]),
            'onlinePaymentReady' => (bool) config('resto.public_ordering.online_payment_ready', false),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveEstablishment(string $uuid): array
    {
        $context = $this->ordering->findOpenEstablishment($uuid);

        if ($context === null) {
            abort(404);
        }

        return $context;
    }

    /**
     * @param  array<string, bool|null>  $settings
     * @return array<int, array{value: string, label: string, source: string}>
     */
    private function channels(array $settings, bool $hasTable): array
    {
        $channels = [];

        if ($hasTable) {
            $channels[] = ['value' => 'dine_in', 'label' => 'Sur place', 'source' => 'qr'];
        } elseif ($settings['counter_ordering_enabled']) {
            $channels[] = ['value' => 'dine_in', 'label' => 'Sur place', 'source' => 'kiosk'];
        }

        if ($settings['takeaway_ordering_enabled']) {
            $channels[] = ['value' => 'takeaway', 'label' => 'À emporter', 'source' => 'web'];
        }

        return $channels;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function unavailable(array $context, string $message): Response
    {
        return Inertia::render('Public/OrderUnavailable', [
            'establishment' => [
                'name' => $context['name'],
                'city' => $context['city'],
            ],
            'message' => $message,
        ]);
    }
}
