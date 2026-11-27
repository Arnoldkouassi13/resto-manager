<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\CashSessionService;
use App\Support\Service\DocumentService;
use App\Support\Service\SyncService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

final class PhaseTwelveConcurrencyTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    /**
     * Les sous-processus doivent voir les données créées par le test.
     */
    public function beginDatabaseTransaction(): void
    {
        // Les verrous MySQL sont validés sur des données commitées.
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        }

        parent::tearDown();
    }

    public function test_concurrent_document_sequences_issue_distinct_numbers(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Le verrou SELECT FOR UPDATE est validé sur MySQL.');
        }

        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $class = addslashes(DocumentService::class);
        $code = sprintf(
            'echo app("%s")->nextNumber(%d, %d, "cash_session", "CS");',
            $class,
            $tenantId,
            $establishmentId,
        );

        $results = $this->runInParallel([$code, $code]);
        $numbers = array_map(static fn ($result): string => trim($result->output()), $results);

        foreach ($numbers as $number) {
            $this->assertMatchesRegularExpression('/^CS-\d{4}-\d{5}$/', $number);
        }

        $this->assertCount(2, array_unique($numbers), 'Deux séquences concurrentes ont produit le même numéro.');
        $this->assertSame(2, (int) DB::table('document_sequences')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('type', 'cash_session')
            ->value('last_number'));
    }

    public function test_only_one_concurrent_cash_closure_succeeds(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Le verrou SELECT FOR UPDATE est validé sur MySQL.');
        }

        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['cashier']->id;

        /** @var CashSessionService $service */
        $service = app(CashSessionService::class);
        $session = $service->open($tenantId, $establishmentId, $userId, 0, 'XOF');

        $class = addslashes(CashSessionService::class);
        $code = sprintf(
            'try { app("%s")->close(%d, %d, %d, 100, %d); echo "CLOSED"; } catch (\\RuntimeException $exception) { echo "REJECTED"; } catch (\\Throwable $exception) { echo get_class($exception).": ".$exception->getMessage(); exit(3); }',
            $class,
            $tenantId,
            $establishmentId,
            (int) $session['id'],
            $userId,
        );

        $results = $this->runInParallel([$code, $code]);
        $successes = count(array_filter(
            $results,
            static fn ($result): bool => trim($result->output()) === 'CLOSED',
        ));

        $this->assertSame(1, $successes, 'Une seule clôture concurrente doit aboutir.');
        $this->assertSame('closed', DB::table('cash_sessions')->where('id', $session['id'])->value('status'));
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'cash.session_closed')
            ->count());
    }

    public function test_concurrent_offline_replay_creates_one_sale_only(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('La contrainte unique est validée sur MySQL.');
        }

        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['cashier']->id;
        $payload = [
            'uuid' => '1f0e0d12-9d6a-4c9b-8f7d-cecec90f1234',
            'idempotency_key' => 'concurrent-sync-'.uniqid(),
            'client_created_at' => now()->toIso8601String(),
            'lines' => [[
                'product_id' => (int) $scenario['product_id'],
                'quantity' => 1,
                'unit_price_minor' => 1500,
            ]],
        ];

        $class = addslashes(SyncService::class);
        $code = sprintf(
            'try { $result = app("%s")->replaySale(%d, %d, %d, %s); echo $result["replayed"] ? "REPLAY" : "CREATED"; } catch (\\Throwable $exception) { echo get_class($exception); }',
            $class,
            $tenantId,
            $establishmentId,
            $userId,
            var_export($payload, true),
        );

        $results = $this->runInParallel([$code, $code]);
        $created = count(array_filter(
            $results,
            static fn ($result): bool => trim($result->output()) === 'CREATED',
        ));

        $this->assertLessThanOrEqual(1, $created, 'Deux rejeux concurrents ont créé deux ventes.');
        $this->assertSame(1, DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $payload['idempotency_key'])
            ->count());
        $this->assertSame(1, DB::table('sale_items')->where('tenant_id', $tenantId)->count());
        $this->assertSame(1, DB::table('sync_events')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $payload['idempotency_key'])
            ->count());
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<int, InvokedProcess>
     */
    private function runInParallel(array $codes): array
    {
        /** @var array<string, mixed> $connection */
        $connection = config('database.connections.mysql');
        $environment = [
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
        ];

        $pending = array_map(
            fn (string $code) => Process::env($environment)->start([PHP_BINARY, 'artisan', 'tinker', '--execute', $code]),
            $codes,
        );

        return array_map(static fn ($process) => $process->wait(), $pending);
    }
}
