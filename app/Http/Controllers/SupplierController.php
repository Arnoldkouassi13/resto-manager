<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class SupplierController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();

        $suppliers = DB::table('suppliers')
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'code',
                'contact_name',
                'email',
                'phone',
                'address',
                'is_active',
            ])
            ->map(fn ($supplier) => [
                'id' => (int) $supplier->id,
                'name' => (string) $supplier->name,
                'code' => $supplier->code,
                'contact_name' => $supplier->contact_name,
                'email' => $supplier->email,
                'phone' => $supplier->phone,
                'address' => $supplier->address,
                'is_active' => (bool) $supplier->is_active,
            ])
            ->all();

        return Inertia::render('Suppliers/Index', [
            'suppliers' => $suppliers,
            'can' => [
                'view' => $request->user()->hasPermission('suppliers.view'),
                'manage' => $request->user()->hasPermission('suppliers.manage'),
            ],
        ]);
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $this->validateSupplier($request, $tenantId);

        $supplierId = DB::table('suppliers')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'code' => $this->nullableCode($data['code'] ?? null),
            'contact_name' => $data['contact_name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log('supplier.created', null, [], $data, [
            'tenant_id' => $tenantId,
            'supplier_id' => $supplierId,
        ], 'Fournisseur créé : '.$data['name']);

        return back()->with('success', 'Fournisseur créé.');
    }

    public function update(Request $request, TenantContext $context, int $supplier): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('suppliers', $tenantId, $supplier);

        if ($existing === null) {
            abort(404);
        }

        $data = $this->validateSupplier($request, $tenantId, $supplier);
        $newValues = [
            'name' => $data['name'],
            'code' => $this->nullableCode($data['code'] ?? null),
            'contact_name' => $data['contact_name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];

        DB::table('suppliers')->where('id', $supplier)->where('tenant_id', $tenantId)
            ->update($newValues + ['updated_at' => now()]);

        $this->audit->log('supplier.updated', null, (array) $existing, $newValues, [
            'tenant_id' => $tenantId,
            'supplier_id' => $supplier,
        ], 'Fournisseur mis à jour : '.$newValues['name']);

        return back()->with('success', 'Fournisseur mis à jour.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSupplier(Request $request, int $tenantId, ?int $supplier = null): array
    {
        $uniqueCode = Rule::unique('suppliers', 'code')
            ->where(fn ($query) => $query->where('tenant_id', $tenantId));

        if ($supplier !== null) {
            $uniqueCode->ignore($supplier, 'id');
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'code' => ['nullable', 'string', 'max:40', $uniqueCode],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
        ]);
    }

    private function nullableCode(mixed $code): ?string
    {
        if ($code === null || trim((string) $code) === '') {
            return null;
        }

        return trim((string) $code);
    }

    private function findTenantRow(string $table, int $tenantId, int $id): ?object
    {
        return DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();
    }
}
