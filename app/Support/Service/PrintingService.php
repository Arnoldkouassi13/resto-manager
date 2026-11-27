<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * File d'impression : les jobs restent « queued » tant qu'aucun pilote réel
 * n'a confirmé l'impression. Le PDF reste disponible en secours permanent.
 */
final class PrintingService
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly SettingService $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{job_id: int, printer_id: int, document_id: int, status: string, paper_size: string}
     */
    public function enqueue(
        int $tenantId,
        int $establishmentId,
        int $documentId,
        ?int $printerId,
        int $userId,
    ): array {
        $document = $this->documents->find($tenantId, $establishmentId, $documentId);
        $paperSize = (string) $this->settings->get('printer_paper_size');

        $printerQuery = DB::table('printers')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true);

        if ($printerId !== null) {
            $printer = (clone $printerQuery)->where('id', $printerId)->first();
        } else {
            $printer = (clone $printerQuery)->where('paper_size', $paperSize)->orderBy('id')->first();
        }

        if ($printer === null) {
            throw new RuntimeException(sprintf('Aucune imprimante active en %s dans cet établissement.', $paperSize));
        }

        $now = now();
        $jobId = (int) DB::table('print_jobs')->insertGetId([
            'tenant_id' => $tenantId,
            'printer_id' => (int) $printer->id,
            'document_id' => (int) $document->id,
            'status' => 'queued',
            'attempts' => 0,
            'error_message' => null,
            'printed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->log(
            'print_job.queued',
            null,
            [],
            [
                'print_job_id' => $jobId,
                'document_id' => (int) $document->id,
                'printer_id' => (int) $printer->id,
            ],
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'document_number' => $document->number,
            ],
            sprintf('Document %s mis en file d’impression.', $document->number),
        );

        return [
            'job_id' => $jobId,
            'printer_id' => (int) $printer->id,
            'document_id' => (int) $document->id,
            'status' => 'queued',
            'paper_size' => (string) $printer->paper_size,
        ];
    }
}
