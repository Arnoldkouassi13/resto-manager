<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Stocks\StockMovementService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class StockConcurrencyTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    /**
     * Les sous-processus doivent voir les données créées par le test : la
     * transaction PHPUnit est donc volontairement désactivée ici.
     */
    public function beginDatabaseTransaction(): void
    {
        // Les mouvements concurrents sont validés sur des données commitées.
    }

    /**
     * Les données commitées par ce test ne doivent jamais contaminer la suite.
     */
    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        }

        parent::tearDown();
    }

    public function test_two_concurrent_exits_cannot_consume_the_same_last_unit(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Le verrou SELECT FOR UPDATE est validé sur MySQL.');
        }

        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => (int) DB::table('units')->where('code', 'PC')->value('id'),
            'name' => 'Dernier article',
            'slug' => 'dernier-article-'.uniqid(),
            'sku' => 'CONC-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->where('code', 'PC')->value('id');

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);
        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 1,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'AJU-CONCURRENCY-'.uniqid(),
        ]);

        $connection = config('database.connections.mysql');
        $environment = [
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
        ];

        $class = addslashes(StockMovementService::class);
        $buildCode = function (string $reference) use ($class, $tenantId, $establishmentId, $productId, $unitId): string {
            $payload = sprintf(
                '["tenant_id"=>%d,"establishment_id"=>%d,"product_id"=>%d,"unit_id"=>%d,"direction"=>"out","quantity"=>1,"type"=>"sale","source_type"=>"sale","source_id"=>%d,"reference"=>"%s"]',
                $tenantId,
                $establishmentId,
                $productId,
                $unitId,
                $tenantId,
                $reference,
            );

            return sprintf(
                'try { app("%s")->record(%s); echo "OK"; } catch (\\App\\Exceptions\\InsufficientStockException $exception) { echo "NO_STOCK"; exit(2); } catch (\\Throwable $exception) { echo get_class($exception).": ".$exception->getMessage(); exit(3); }',
                $class,
                $payload,
            );
        };

        $first = Process::env($environment)->start([PHP_BINARY, 'artisan', 'tinker', '--execute', $buildCode('VTE-CONC-A-'.uniqid())]);
        $second = Process::env($environment)->start([PHP_BINARY, 'artisan', 'tinker', '--execute', $buildCode('VTE-CONC-B-'.uniqid())]);
        $firstResult = $first->wait();
        $secondResult = $second->wait();

        $successes = collect([$firstResult, $secondResult])
            ->filter(fn ($result) => $result->successful() && trim($result->output()) === 'OK')
            ->count();

        $this->assertSame(1, $successes, 'Un seul débit peut consommer le dernier article.');
        $this->assertSame(0.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->sum('quantity'));
        $this->assertSame(2, DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->count());
    }
}
