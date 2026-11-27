<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->char('code', 2)->unique('countries_code_unique');
            $table->string('name', 120);
            $table->string('currency_code', 3)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->char('code', 3)->unique('currencies_code_unique');
            $table->string('name', 120);
            $table->string('symbol', 12)->nullable();
            $table->unsignedTinyInteger('exponent')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('from_currency_id')->constrained('currencies')->restrictOnDelete();
            $table->foreignId('to_currency_id')->constrained('currencies')->restrictOnDelete();
            $table->decimal('rate', 20, 8);
            $table->date('effective_at');
            $table->string('source', 80)->nullable();
            $table->timestamps();

            $table->unique(['from_currency_id', 'to_currency_id', 'effective_at'], 'exchange_rates_pair_date_unique');
            $table->index(['from_currency_id', 'effective_at'], 'exchange_rates_from_date_idx');
        });

        Schema::create('timezones', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64)->unique('timezones_name_unique');
            $table->string('label', 120);
            $table->smallInteger('utc_offset_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 20)->unique('units_code_unique');
            $table->string('name', 120);
            $table->string('dimension', 40)->nullable()->index();
            $table->unsignedTinyInteger('decimals')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('unit_conversions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('from_unit_id')->constrained('units')->restrictOnDelete();
            $table->foreignId('to_unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('factor', 20, 8);
            $table->timestamps();

            $table->unique(['from_unit_id', 'to_unit_id'], 'unit_conversions_pair_unique');
        });

        Schema::create('tax_rates', function (Blueprint $table): void {
            $table->id();
            $table->char('country_code', 2);
            $table->string('code', 40);
            $table->string('name', 120);
            $table->decimal('percentage', 5, 2);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['country_code', 'code'], 'tax_rates_country_code_unique');
            $table->index(['country_code', 'is_active'], 'tax_rates_country_active_idx');
        });

        Schema::create('plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique('plans_code_unique');
            $table->string('name', 80);
            $table->integer('max_establishments')->default(1);
            $table->integer('max_users')->default(5);
            $table->boolean('offline_sales')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('unit_conversions');
        Schema::dropIfExists('units');
        Schema::dropIfExists('timezones');
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('currencies');
        Schema::dropIfExists('countries');
    }
};
