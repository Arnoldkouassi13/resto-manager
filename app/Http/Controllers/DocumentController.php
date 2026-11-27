<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\DocumentService;
use App\Support\Service\PrintingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class DocumentController extends Controller
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly PrintingService $printing,
    ) {}

    public function index(Request $request, TenantContext $context): InertiaResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $documents = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($document) => [
                'id' => (int) $document->id,
                'type' => (string) $document->type,
                'number' => (string) $document->number,
                'status' => (string) $document->status,
                'source_type' => $document->source_type,
                'source_id' => $document->source_id === null ? null : (int) $document->source_id,
                'issued_at' => $document->issued_at,
                'created_at' => $document->created_at,
            ])
            ->all();

        $jobs = DB::table('print_jobs')
            ->join('printers', 'printers.id', '=', 'print_jobs.printer_id')
            ->where('print_jobs.tenant_id', $tenantId)
            ->where('printers.establishment_id', $establishmentId)
            ->orderByDesc('print_jobs.id')
            ->limit(60)
            ->get([
                'print_jobs.id',
                'print_jobs.document_id',
                'print_jobs.status',
                'print_jobs.attempts',
                'print_jobs.error_message',
                'print_jobs.printed_at',
                'print_jobs.created_at',
                'printers.name as printer_name',
                'printers.paper_size',
            ])
            ->map(fn ($job) => [
                'id' => (int) $job->id,
                'document_id' => (int) $job->document_id,
                'status' => (string) $job->status,
                'attempts' => (int) $job->attempts,
                'error_message' => $job->error_message,
                'printed_at' => $job->printed_at,
                'created_at' => $job->created_at,
                'printer_name' => (string) $job->printer_name,
                'paper_size' => (string) $job->paper_size,
            ])
            ->all();

        $printers = DB::table('printers')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'paper_size'])
            ->map(fn ($printer) => [
                'id' => (int) $printer->id,
                'name' => (string) $printer->name,
                'paper_size' => (string) $printer->paper_size,
            ])
            ->all();

        return Inertia::render('Documents/Index', [
            'documents' => $documents,
            'jobs' => $jobs,
            'printers' => $printers,
            'can' => [
                'print' => $request->user()->hasPermission('documents.print', $establishment),
                'managePrinters' => $request->user()->hasPermission('printers.manage', $establishment),
            ],
        ]);
    }

    public function pdf(TenantContext $context, int $document): HttpResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->assertDocumentExists($tenantId, $establishmentId, $document);

        $pdf = $this->documents->pdf($tenantId, $establishmentId, $document);

        return response($pdf['content'], 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="'.$pdf['filename'].'"')
            ->header('Cache-Control', 'private, no-store');
    }

    public function print(Request $request, TenantContext $context, int $document): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->assertDocumentExists($tenantId, $establishmentId, $document);

        $data = $request->validate([
            'printer_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $printerId = ($data['printer_id'] ?? null) === null ? null : (int) $data['printer_id'];

        if ($printerId !== null) {
            $exists = DB::table('printers')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('is_active', true)
                ->where('id', $printerId)
                ->exists();

            if (! $exists) {
                abort(404);
            }
        }

        try {
            $this->printing->enqueue(
                $tenantId,
                $establishmentId,
                $document,
                $printerId,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
                throw ValidationException::withMessages(['printer_id' => $exception->getMessage()]);
            }

            throw $exception;
        }

        return back()->with('success', 'Document ajouté à la file d’impression (PDF disponible en secours).');
    }

    private function assertDocumentExists(int $tenantId, int $establishmentId, int $documentId): void
    {
        $exists = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $documentId)
            ->exists();

        if (! $exists) {
            abort(404);
        }
    }
}
