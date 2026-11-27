<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\ReportService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Throwable;

final class ReportController extends Controller
{
    private const LABELS = [
        'sales' => 'Ventes',
        'margins' => 'Marges',
        'stocks' => 'Stocks',
        'cash' => 'Caisse',
        'purchases' => 'Achats',
        'expenses' => 'Dépenses',
        'treasury' => 'Trésorerie',
    ];

    public function __construct(private readonly ReportService $reports) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $type = (string) $request->query('type', 'sales');
        if (! array_key_exists($type, self::LABELS)) {
            $type = 'sales';
        }

        $from = $this->date($request->query('from'), now()->startOfMonth()->toDateString());
        $to = $this->date($request->query('to'), now()->toDateString());

        $documents = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('type', 'report')
            ->orderByDesc('id')
            ->limit(40)
            ->get(['id', 'number', 'metadata', 'issued_at'])
            ->map(fn ($document) => [
                'id' => (int) $document->id,
                'number' => (string) $document->number,
                'report_type' => (string) ($this->decode($document->metadata)['report_type'] ?? ''),
                'from' => (string) ($this->decode($document->metadata)['from'] ?? ''),
                'to' => (string) ($this->decode($document->metadata)['to'] ?? ''),
                'issued_at' => $document->issued_at,
            ])
            ->all();

        $generatedId = $request->integer('generated');
        $result = null;

        if ($generatedId > 0) {
            $document = DB::table('documents')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('type', 'report')
                ->where('id', $generatedId)
                ->first();

            if ($document !== null) {
                $metadata = $this->decode($document->metadata);
                $result = [
                    'id' => (int) $document->id,
                    'number' => (string) $document->number,
                    'report_type' => (string) ($metadata['report_type'] ?? ''),
                    'from' => (string) ($metadata['from'] ?? ''),
                    'to' => (string) ($metadata['to'] ?? ''),
                    'currency_code' => (string) ($metadata['currency_code'] ?? $establishment->currency),
                    'lines' => $metadata['lines'] ?? [],
                    'totals' => $metadata['totals'] ?? [],
                    'sources' => $metadata['sources'] ?? [],
                    'issued_at' => $document->issued_at,
                ];
            }
        }

        return Inertia::render('Reports/Index', [
            'types' => collect(self::LABELS)
                ->map(fn (string $label, string $key) => ['value' => $key, 'label' => $label])
                ->values()
                ->all(),
            'documents' => $documents,
            'result' => $result,
            'filters' => ['type' => $type, 'from' => $from, 'to' => $to],
            'can' => [
                'generate' => $request->user()->hasPermission('reports.view', $establishment),
            ],
        ]);
    }

    public function generate(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(self::LABELS))],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        try {
            $report = $this->reports->generate(
                $tenantId,
                $establishmentId,
                $data['type'],
                $data['from'],
                $data['to'],
                (string) $establishment->currency,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            if ($exception instanceof InvalidArgumentException) {
                throw ValidationException::withMessages(['type' => $exception->getMessage()]);
            }

            throw $exception;
        }

        return redirect()->route('reports.index', [
            'type' => $data['type'],
            'from' => $data['from'],
            'to' => $data['to'],
            'generated' => $report['id'],
        ])->with('success', sprintf('Rapport %s matérialisé dans le document %s.', self::LABELS[$data['type']], $report['number']));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $metadata): array
    {
        if (! is_string($metadata) || $metadata === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function date(mixed $value, string $fallback): string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return $fallback;
        }

        $parts = explode('-', $value);

        return checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0]) ? $value : $fallback;
    }
}
