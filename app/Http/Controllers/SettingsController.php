<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Audit\AuditLogger;
use App\Support\Ordering\PublicOrderingService;
use App\Support\Ordering\QrCodeService;
use App\Support\Settings\SettingCatalog;
use App\Support\Settings\SettingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly AuditLogger $audit,
        private readonly PublicOrderingService $ordering,
        private readonly QrCodeService $qrCodes,
    ) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenant = $context->requireTenant();
        $establishment = $context->requireEstablishment();
        $tenantId = $context->requireTenantId();

        $stations = DB::table('preparation_stations')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishment->getKey())
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'kind', 'is_active'])
            ->map(fn ($station) => [
                'id' => (int) $station->id,
                'code' => $station->code,
                'name' => $station->name,
                'kind' => $station->kind,
                'is_active' => (bool) $station->is_active,
            ])
            ->all();

        $stationNames = collect($stations)->pluck('name', 'id');
        $establishmentId = (int) $establishment->getKey();

        $printers = DB::table('printers')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishment->getKey())
            ->orderBy('name')
            ->get(['id', 'station_id', 'name', 'driver', 'connection', 'paper_size', 'is_active'])
            ->map(fn ($printer) => [
                'id' => (int) $printer->id,
                'station_id' => $printer->station_id === null ? null : (int) $printer->station_id,
                'station_name' => $printer->station_id === null
                    ? null
                    : ($stationNames[$printer->station_id] ?? null),
                'name' => $printer->name,
                'driver' => $printer->driver,
                'connection' => $printer->connection,
                'paper_size' => $printer->paper_size,
                'is_active' => (bool) $printer->is_active,
            ])
            ->all();

        $orderingSettings = $this->ordering->settingsFor($tenantId, $establishmentId);
        $publicOrderUrl = route('public.order.show', ['establishment' => $establishment->uuid]);

        $orderingTables = $this->orderingTables($tenantId, $establishmentId, $publicOrderUrl);

        return Inertia::render('Settings/Index', [
            'settings' => $this->settings->all(),
            'catalog' => [
                'scopes' => [
                    ['value' => SettingCatalog::SCOPE_TENANT, 'label' => 'Entreprise'],
                    ['value' => SettingCatalog::SCOPE_ESTABLISHMENT, 'label' => 'Établissement'],
                ],
                'currencies' => $this->currencyOptions(),
                'timezones' => $this->timezoneOptions(),
            ],
            'stations' => $stations,
            'printers' => $printers,
            'ordering' => [
                ...$orderingSettings,
                'public_url' => $publicOrderUrl,
                'kiosk_url' => route('public.order.kiosk', ['establishment' => $establishment->uuid]),
                'tables' => $orderingTables,
                'online_payment_ready' => (bool) config('resto.public_ordering.online_payment_ready', false),
            ],
            'scopeDefault' => SettingCatalog::SCOPE_ESTABLISHMENT,
            'can' => [
                'manage_settings' => $request->user()->hasPermission('settings.manage'),
                'manage_printers' => $request->user()->hasPermission('printers.manage'),
            ],
            'context' => [
                'tenant_name' => $tenant->name,
                'establishment_name' => $establishment->name,
            ],
        ]);
    }

    /**
     * Planche de QR de table prête à imprimer pour la salle.
     */
    public function qrSheet(TenantContext $context): Response
    {
        $tenant = $context->requireTenant();
        $establishment = $context->requireEstablishment();
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $establishment->getKey();
        $publicOrderUrl = route('public.order.show', ['establishment' => $establishment->uuid]);

        return Inertia::render('Print/QrSheet', [
            'establishment' => [
                'name' => $establishment->name,
                'tenant_name' => $tenant->name,
            ],
            'tables' => $this->orderingTables($tenantId, $establishmentId, $publicOrderUrl),
            'publicUrl' => $publicOrderUrl,
            'backUrl' => route('settings.index'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in([SettingCatalog::SCOPE_TENANT, SettingCatalog::SCOPE_ESTABLISHMENT])],
            'key' => ['required', Rule::in(SettingCatalog::keys())],
        ]);

        $definition = SettingCatalog::definition($data['key']);

        if (! in_array($data['scope'], $definition['scopes'], true)) {
            throw ValidationException::withMessages([
                'scope' => 'Ce paramètre ne peut pas être défini à ce niveau.',
            ]);
        }

        $value = $request->validate([
            'value' => SettingCatalog::rules($data['key']),
        ])['value'];

        $this->settings->save($data['scope'], $data['key'], $value);

        return back()->with('success', 'Paramètre enregistré et audité.');
    }

    public function updateOrdering(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'table_ordering_enabled' => ['required', 'boolean'],
            'counter_ordering_enabled' => ['required', 'boolean'],
            'takeaway_ordering_enabled' => ['required', 'boolean'],
            'online_payment_enabled' => ['required', 'boolean'],
            'notice' => ['nullable', 'string', 'max:500'],
        ]);

        $this->ordering->saveSettings($tenantId, $establishmentId, $data);

        return back()->with('success', 'Commande publique mise à jour et auditée.');
    }

    public function storeStation(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => [
                'required',
                'string',
                'max:40',
                'regex:/^[a-zA-Z0-9_-]+$/',
                Rule::unique('preparation_stations', 'code')
                    ->where(fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('establishment_id', $establishmentId)),
            ],
            'kind' => ['required', Rule::in(['kitchen', 'bar', 'other'])],
            'is_active' => ['boolean'],
        ]);

        DB::table('preparation_stations')->insert([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'code' => $data['code'],
            'name' => $data['name'],
            'kind' => $data['kind'],
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log(
            'station.created',
            null,
            [],
            $data,
            ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId],
            'Poste de préparation créé.',
        );

        return back()->with('success', 'Poste de préparation créé.');
    }

    public function updateStation(Request $request, TenantContext $context, int $station): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = $context->requireEstablishment()->getKey();

        $existing = DB::table('preparation_stations')
            ->where('id', $station)
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->first();

        if ($existing === null) {
            abort(404);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => [
                'required',
                'string',
                'max:40',
                'regex:/^[a-zA-Z0-9_-]+$/',
                Rule::unique('preparation_stations', 'code')
                    ->where(fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('establishment_id', $establishmentId))
                    ->ignore($station),
            ],
            'kind' => ['required', Rule::in(['kitchen', 'bar', 'other'])],
            'is_active' => ['boolean'],
        ]);

        $newValues = [
            'name' => $data['name'],
            'code' => $data['code'],
            'kind' => $data['kind'],
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];

        DB::table('preparation_stations')
            ->where('id', $station)
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->update($newValues + ['updated_at' => now()]);

        $this->audit->log(
            'station.updated',
            null,
            [
                'name' => $existing->name,
                'code' => $existing->code,
                'kind' => $existing->kind,
                'is_active' => (bool) $existing->is_active,
            ],
            $newValues,
            ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId, 'station_id' => $station],
            'Poste de préparation mis à jour.',
        );

        return back()->with('success', 'Poste de préparation mis à jour.');
    }

    public function storePrinter(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = $context->requireEstablishment()->getKey();

        $data = $this->validatePrinter($request, $tenantId, $establishmentId);

        DB::table('printers')->insert([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'station_id' => $data['station_id'],
            'name' => $data['name'],
            'driver' => $data['driver'],
            'connection' => $data['connection'],
            'paper_size' => $data['paper_size'],
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log(
            'printer.created',
            null,
            [],
            $data,
            ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId],
            'Imprimante créée.',
        );

        return back()->with('success', 'Imprimante créée.');
    }

    public function updatePrinter(Request $request, TenantContext $context, int $printer): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = $context->requireEstablishment()->getKey();

        $existing = DB::table('printers')
            ->where('id', $printer)
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->first();

        if ($existing === null) {
            abort(404);
        }

        $data = $this->validatePrinter($request, $tenantId, $establishmentId, $printer);

        $newValues = [
            'station_id' => $data['station_id'],
            'name' => $data['name'],
            'driver' => $data['driver'],
            'connection' => $data['connection'],
            'paper_size' => $data['paper_size'],
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];

        DB::table('printers')
            ->where('id', $printer)
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->update($newValues + ['updated_at' => now()]);

        $this->audit->log(
            'printer.updated',
            null,
            [
                'name' => $existing->name,
                'driver' => $existing->driver,
                'paper_size' => $existing->paper_size,
                'is_active' => (bool) $existing->is_active,
            ],
            $newValues,
            ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId, 'printer_id' => $printer],
            'Imprimante mise à jour.',
        );

        return back()->with('success', 'Imprimante mise à jour.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePrinter(Request $request, int $tenantId, int $establishmentId, ?int $ignore = null): array
    {
        $nameRule = Rule::unique('printers', 'name')
            ->where(fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId));

        if ($ignore !== null) {
            $nameRule->ignore($ignore);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:120', $nameRule],
            'station_id' => [
                'nullable',
                Rule::exists('preparation_stations', 'id')
                    ->where(fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('establishment_id', $establishmentId)),
            ],
            'driver' => ['required', Rule::in(['escpos', 'network', 'pdf'])],
            'connection' => ['nullable', 'string', 'max:120'],
            'paper_size' => ['required', Rule::in(['58mm', '80mm'])],
            'is_active' => ['boolean'],
        ]);
    }

    /**
     * @return array<int, array{id: int, code: string, name: string, zone_name: string|null, url: string, qr: string}>
     */
    private function orderingTables(int $tenantId, int $establishmentId, string $publicOrderUrl): array
    {
        return DB::table('dining_tables')
            ->leftJoin('service_zones', function ($join): void {
                $join->on('service_zones.id', '=', 'dining_tables.zone_id')
                    ->on('service_zones.tenant_id', '=', 'dining_tables.tenant_id');
            })
            ->where('dining_tables.tenant_id', $tenantId)
            ->where('dining_tables.establishment_id', $establishmentId)
            ->where('dining_tables.is_active', true)
            ->orderBy('dining_tables.code')
            ->get([
                'dining_tables.id',
                'dining_tables.code',
                'dining_tables.name',
                'service_zones.name as zone_name',
            ])
            ->map(function ($table) use ($tenantId, $establishmentId, $publicOrderUrl): array {
                $token = $this->ordering->ensureTableToken(
                    $tenantId,
                    $establishmentId,
                    (int) $table->id,
                );

                $url = $publicOrderUrl.'?table='.urlencode((string) $token);

                return [
                    'id' => (int) $table->id,
                    'code' => (string) $table->code,
                    'name' => (string) $table->name,
                    'zone_name' => $table->zone_name,
                    'url' => $url,
                    'qr' => $this->qrCodes->dataUri($url, 240, 8),
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function currencyOptions(): array
    {
        $options = DB::table('currencies')
            ->orderBy('code')
            ->get(['code', 'name'])
            ->map(fn ($currency) => [
                'value' => $currency->code,
                'label' => sprintf('%s — %s', $currency->code, $currency->name),
            ])
            ->all();

        if ($options === []) {
            $options[] = [
                'value' => (string) config('resto.currency.code'),
                'label' => sprintf('%s — %s', config('resto.currency.code'), config('resto.currency.symbol')),
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function timezoneOptions(): array
    {
        $options = DB::table('timezones')
            ->orderBy('name')
            ->get(['name', 'label'])
            ->map(fn ($timezone) => ['value' => $timezone->name, 'label' => $timezone->label])
            ->all();

        if ($options === []) {
            $options[] = [
                'value' => (string) config('resto.timezone'),
                'label' => (string) config('resto.timezone'),
            ];
        }

        return $options;
    }
}
