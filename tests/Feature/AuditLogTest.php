<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_entries_cannot_be_updated(): void
    {
        $log = AuditLog::query()->create([
            'action' => 'test.created',
            'description' => 'Entrée initiale.',
            'created_at' => now(),
        ]);

        $log->description = 'Modification interdite.';

        $this->expectException(\LogicException::class);

        $log->save();
    }

    public function test_audit_entries_cannot_be_deleted(): void
    {
        $log = AuditLog::query()->create([
            'action' => 'test.created',
            'description' => 'Entrée initiale.',
            'created_at' => now(),
        ]);

        $this->expectException(\LogicException::class);

        $log->delete();
    }

    public function test_audit_entries_persist_metadata_and_request_context(): void
    {
        $log = AuditLog::query()->create([
            'action' => 'test.metadata',
            'metadata' => ['source' => 'phpunit', 'attempt' => 1],
            'request_id' => '3f0d4d3e-6f6c-4d0f-9a3e-6f0e6f0e6f0e',
            'created_at' => now(),
        ]);

        $fresh = AuditLog::query()->findOrFail($log->id);

        $this->assertSame(['source' => 'phpunit', 'attempt' => 1], $fresh->metadata);
        $this->assertSame('3f0d4d3e-6f6c-4d0f-9a3e-6f0e6f0e6f0e', $fresh->request_id);
    }
}
