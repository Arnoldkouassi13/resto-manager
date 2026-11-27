<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Numérotation, matérialisation et rendu PDF des documents métier.
 *
 * Aucune dépendance tierce n'est ajoutée : le PDF de secours est un PDF 1.4
 * minimal, lisible par un navigateur ou une imprimante sans pilote réel.
 */
final class DocumentService
{
    private const PREFIXES = [
        'receipt' => 'RCP',
        'report' => 'RPT',
        'invoice' => 'FAC',
        'bill' => 'ADD',
        'kitchen_ticket' => 'BON',
        'bar_ticket' => 'BON',
        'supplier_order' => 'CMD',
        'reception' => 'RCV',
        'refund' => 'RMB',
        'cash_session' => 'CS',
        'sale' => 'VTE',
        'order' => 'CMD',
        'station_ticket' => 'BON',
        'other' => 'DOC',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array{id: int, number: string, type: string}
     */
    public function create(
        int $tenantId,
        int $establishmentId,
        string $type,
        ?string $sourceType,
        ?int $sourceId,
        array $metadata,
        ?int $createdBy,
        ?string $number = null,
    ): array {
        if (! isset(self::PREFIXES[$type])) {
            throw new InvalidArgumentException('Type de document inconnu.');
        }

        $now = now();
        $number = $number ?? $this->nextNumber($tenantId, $establishmentId, $type, self::PREFIXES[$type]);

        $id = (int) DB::table('documents')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'type' => $type,
            'number' => $number,
            'status' => 'issued',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'issued_at' => $now,
            'created_by' => $createdBy,
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->log(
            'document.issued',
            null,
            [],
            [
                'document_id' => $id,
                'number' => $number,
                'type' => $type,
            ],
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
            ],
            sprintf('Document %s émis.', $number),
        );

        return ['id' => $id, 'number' => $number, 'type' => $type];
    }

    public function nextNumber(int $tenantId, int $establishmentId, string $type, string $prefix): string
    {
        return DB::transaction(function () use ($tenantId, $establishmentId, $type, $prefix): string {
            $year = (int) now()->year;
            $scope = [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'type' => $type,
                'year' => $year,
            ];

            $now = now();

            // Insertion idempotente : deux transactions peuvent croire que la
            // séquence n’existe pas encore. Le verrou suivant lit toujours la
            // ligne gagnante et l’incrément une seule fois par numéro émis.
            DB::table('document_sequences')->insertOrIgnore($scope + [
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sequence = DB::table('document_sequences')->where($scope)->lockForUpdate()->first();
            $number = (int) $sequence->last_number + 1;

            DB::table('document_sequences')->where('id', $sequence->id)->update([
                'last_number' => $number,
                'updated_at' => $now,
            ]);

            return sprintf('%s-%04d-%05d', $prefix, $year, $number);
        });
    }

    public function find(int $tenantId, int $establishmentId, int $documentId): object
    {
        $document = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $documentId)
            ->first();

        if ($document === null) {
            throw new RuntimeException('Document introuvable dans cet établissement.');
        }

        return $document;
    }

    /**
     * @return array{filename: string, content: string}
     */
    public function pdf(int $tenantId, int $establishmentId, int $documentId): array
    {
        $document = $this->find($tenantId, $establishmentId, $documentId);
        $metadata = $this->decode($document->metadata);
        $title = strtoupper(str_replace('_', ' ', (string) $document->type));
        $lines = [
            $title,
            sprintf('Numéro : %s', $document->number),
            sprintf('Émis le : %s', $document->issued_at ?? '—'),
        ];

        if (isset($metadata['report_type'])) {
            $lines[] = sprintf('Rapport : %s', (string) $metadata['report_type']);
            $lines[] = sprintf('Période : %s – %s', (string) ($metadata['from'] ?? '—'), (string) ($metadata['to'] ?? '—'));
        }

        $lines[] = '';

        foreach (($metadata['lines'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }

            $label = (string) ($line['label'] ?? 'Ligne');
            $quantity = isset($line['quantity']) ? (string) $line['quantity'] : '';
            $total = isset($line['total_minor']) ? (string) $line['total_minor'] : '';
            $lines[] = trim(sprintf('%s %s %s', $label, $quantity, $total));
        }

        $lines[] = '';

        $totals = isset($metadata['totals']) && is_array($metadata['totals'])
            ? $metadata['totals']
            : $metadata;

        foreach ([
            'subtotal_minor' => 'Sous-total',
            'tax_minor' => 'Taxes',
            'discount_minor' => 'Remise',
            'gross_minor' => 'Brut',
            'confirmed_minor' => 'Confirmé',
            'pending_minor' => 'En attente',
            'refunded_minor' => 'Remboursé',
            'net_minor' => 'Net',
            'margin_minor' => 'Marge',
            'unpriced_items' => 'Lignes sans pièce',
            'in_quantity' => 'Entrées',
            'out_quantity' => 'Sorties',
            'net_quantity' => 'Quantité nette',
            'movements' => 'Mouvements',
            'closed_sessions' => 'Sessions clôturées',
            'difference_minor' => 'Écart',
            'purchases_minor' => 'Achats',
            'total_minor' => 'Total',
        ] as $key => $label) {
            if (isset($totals[$key])) {
                $lines[] = sprintf('%s : %s %s', $label, (string) $totals[$key], (string) ($metadata['currency_code'] ?? ''));
            }
        }

        if (isset($metadata['sources']) && is_array($metadata['sources']) && $metadata['sources'] !== []) {
            $lines[] = '';
            $lines[] = 'Pièces : '.implode(', ', array_slice(array_map('strval', $metadata['sources']), 0, 10));
        }

        if ($metadata !== []) {
            $lines[] = '';
            $lines[] = 'Document généré par Resto Manager.';
        }

        $content = $this->renderPdf($lines);

        return [
            'filename' => $document->number.'.pdf',
            'content' => $content,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function renderPdf(array $lines): string
    {
        $stream = "BT\n/F1 11 Tf\n50 792 Td\n14 TL\n";

        foreach ($lines as $line) {
            $normalized = mb_convert_encoding($line, 'Windows-1252', 'UTF-8');
            $stream .= '('.$this->escapePdf((string) $normalized).") Tj\nT*\n";
        }

        $stream .= "ET\n";

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($stream), $stream),
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $index + 1, $object);
        }

        $xrefOffset = strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n", count($objects) + 1);
        $pdf .= "0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objects) + 1, $xrefOffset);

        return $pdf;
    }

    private function escapePdf(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
