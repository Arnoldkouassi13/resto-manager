<?php

declare(strict_types=1);

use App\Support\Catalog\CatalogKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, array{table: string, name: string, expression: string}>
     */
    private const CHECKS = [
        [
            'table' => 'product_prices',
            'name' => 'product_prices_amounts_nonnegative',
            'expression' => 'price_minor >= 0 AND (cost_minor IS NULL OR cost_minor >= 0)',
        ],
        [
            'table' => 'recipe_versions',
            'name' => 'recipe_versions_yield_positive',
            'expression' => 'version > 0 AND yield_quantity > 0',
        ],
        [
            'table' => 'recipe_items',
            'name' => 'recipe_items_quantity_positive',
            'expression' => 'quantity > 0',
        ],
        [
            'table' => 'recipe_snapshots',
            'name' => 'recipe_snapshots_yield_positive',
            'expression' => 'yield_quantity > 0 AND version > 0',
        ],
        [
            'table' => 'product_availability_overrides',
            'name' => 'product_availability_validity_order',
            'expression' => 'valid_until IS NULL OR valid_from IS NULL OR valid_until > valid_from',
        ],
    ];

    public function up(): void
    {
        Schema::create('recipe_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('recipe_version_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('version');
            $table->string('name', 160);
            $table->decimal('yield_quantity', 14, 3)->unsigned();
            $table->unsignedBigInteger('yield_unit_id');
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->text('ingredients');
            $table->char('ingredients_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'recipe_version_id'], 'recipe_snapshots_version_unique');
            $table->unique(['id', 'tenant_id'], 'recipe_snapshots_id_tenant_unique');
            $table->index(['tenant_id', 'product_id'], 'recipe_snapshots_product_idx');
            $table->foreign(['recipe_version_id', 'tenant_id'], 'recipe_snapshots_version_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipe_versions')
                ->restrictOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'recipe_snapshots_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign('yield_unit_id')->references('id')->on('units')->restrictOnDelete();
        });

        Schema::create('product_availability_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('establishment_id')->nullable();
            $table->boolean('is_available');
            $table->string('reason', 500);
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->string('scope_key', 80);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'product_id', 'scope_key'], 'availability_scope_unique');
            $table->unique(['id', 'tenant_id'], 'availability_id_tenant_unique');
            $table->index(['tenant_id', 'product_id'], 'availability_product_idx');
            $table->foreign(['product_id', 'tenant_id'], 'availability_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->cascadeOnDelete();
            $table->foreign(['variant_id', 'tenant_id'], 'availability_variant_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('product_variants')
                ->cascadeOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'availability_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->cascadeOnDelete();
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->foreign(['recipe_snapshot_id', 'tenant_id'], 'sale_items_recipe_snapshot_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipe_snapshots')
                ->restrictOnDelete();
        });

        Schema::table('product_prices', function (Blueprint $table): void {
            $table->string('price_scope_key', 120)->nullable();
        });

        $this->backfillPriceScopeKeys();

        Schema::table('product_prices', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'product_id', 'price_scope_key'], 'product_prices_business_unique');
        });

        foreach (self::CHECKS as $check) {
            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s)',
                $check['table'],
                $check['name'],
                $check['expression'],
            ));
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite ne nomme pas la contrainte ajoutée par ALTER TABLE : la
            // reconstruction de table est la seule méthode portable ici.
            Schema::table('sale_items', function (Blueprint $table): void {
                $table->dropForeign(['recipe_snapshot_id', 'tenant_id']);
            });
        } else {
            DB::statement('ALTER TABLE sale_items DROP FOREIGN KEY sale_items_recipe_snapshot_tenant_fk');
        }

        $dropCheck = DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE %s DROP CONSTRAINT %s'
            : 'ALTER TABLE %s DROP CHECK %s';

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($dropCheck, $check['table'], $check['name']));
        }

        Schema::table('product_prices', function (Blueprint $table): void {
            $table->dropUnique('product_prices_business_unique');
            $table->dropColumn('price_scope_key');
        });

        Schema::dropIfExists('product_availability_overrides');
        Schema::dropIfExists('recipe_snapshots');
    }

    private function backfillPriceScopeKeys(): void
    {
        DB::table('product_prices')->orderBy('id')->chunkById(500, function ($prices): void {
            foreach ($prices as $price) {
                DB::table('product_prices')->where('id', $price->id)->update([
                    'price_scope_key' => CatalogKeys::priceScopeKey(
                        $price->variant_id === null ? null : (int) $price->variant_id,
                        $price->establishment_id === null ? null : (int) $price->establishment_id,
                        (string) $price->currency_code,
                        $price->effective_at === null ? null : (string) $price->effective_at,
                    ),
                ]);
            }
        });
    }
};
