<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    public function test_manager_can_open_settings_with_resolved_values_and_references(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('settings.0.key', 'currency')
                ->where('settings.0.value', 'XOF')
                ->where('settings.0.source', 'establishment')
                ->where('settings.3.key', 'auto_print_kitchen')
                ->where('settings.3.value', false)
                ->where('settings.3.source', 'global')
                ->where('catalog.scopes.0.value', 'tenant')
                ->where('context.establishment_name', $scenario['plateau']->name)
                ->where('can.manage_settings', true)
                ->where('can.manage_printers', true)
                ->has('stations', 0)
                ->has('printers', 0));
    }

    public function test_cashier_cannot_open_settings(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])
            ->get('/settings')
            ->assertStatus(403)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Errors/Error')
                ->where('status', 403));
    }

    public function test_tenant_setting_is_persisted_and_audited(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->put('/settings', [
                'scope' => 'tenant',
                'key' => 'auto_print_kitchen',
                'value' => true,
            ])
            ->assertRedirect();

        $setting = DB::table('tenant_settings')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('key', 'auto_print_kitchen')
            ->first();

        $this->assertNotNull($setting);
        $this->assertSame('true', $setting->value);
        $this->assertSame('boolean', $setting->value_type);
        $this->assertSame('printing', $setting->group_name);

        $audit = DB::table('audit_logs')
            ->where('action', 'settings.updated')
            ->where('tenant_id', $scenario['tenant']->id)
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($scenario['manager']->id, $audit->user_id);
        $this->assertSame('auto_print_kitchen', json_decode($audit->metadata, true)['key']);
        $this->assertSame('tenant', json_decode($audit->new_values, true)['source']);
        $this->assertTrue(json_decode($audit->new_values, true)['value']);
    }

    public function test_establishment_setting_overrides_the_tenant_value(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->put('/settings', ['scope' => 'tenant', 'key' => 'auto_print_bar', 'value' => true]);

        $this->actingAs($scenario['manager'])
            ->put('/settings', ['scope' => 'establishment', 'key' => 'auto_print_bar', 'value' => false]);

        $this->actingAs($scenario['manager'])
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('settings.4.key', 'auto_print_bar')
                ->where('settings.4.value', false)
                ->where('settings.4.source', 'establishment'));

        $this->assertSame(1, DB::table('tenant_settings')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('key', 'auto_print_bar')
            ->count());
        $this->assertSame(1, DB::table('establishment_settings')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('establishment_id', $scenario['plateau']->id)
            ->where('key', 'auto_print_bar')
            ->count());
    }

    public function test_currency_is_written_once_in_the_tenant_column_and_audited(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->put('/settings', ['scope' => 'tenant', 'key' => 'currency', 'value' => 'EUR'])
            ->assertRedirect();

        $currency = $this->tenantBypass(fn (): string => $scenario['tenant']->fresh()->currency);

        $this->assertSame('EUR', $currency);
        $this->assertSame(0, DB::table('tenant_settings')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('key', 'currency')
            ->count());

        $audit = DB::table('audit_logs')
            ->where('action', 'settings.updated')
            ->first();

        $this->assertSame('XOF', json_decode($audit->old_values, true)['value']);
        $this->assertSame('EUR', json_decode($audit->new_values, true)['value']);
    }

    public function test_an_invalid_scope_is_rejected_without_writing_anything(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->put('/settings', ['scope' => 'establishment', 'key' => 'locale', 'value' => 'en'])
            ->assertSessionHasErrors('scope');

        $this->assertSame(0, DB::table('establishment_settings')
            ->where('key', 'locale')
            ->count());
        $this->assertSame(0, DB::table('audit_logs')
            ->where('action', 'settings.updated')
            ->count());
    }

    public function test_stations_and_printers_are_created_in_the_active_establishment_and_audited(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        $this->actingAs($scenario['manager'])
            ->post('/settings/stations', [
                'name' => 'Cuisine chaude',
                'code' => 'CUISINE',
                'kind' => 'kitchen',
                'is_active' => true,
            ])
            ->assertRedirect();

        $station = DB::table('preparation_stations')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('establishment_id', $scenario['plateau']->id)
            ->where('code', 'CUISINE')
            ->first();

        $this->assertNotNull($station);

        $this->actingAs($scenario['manager'])
            ->post('/settings/printers', [
                'name' => 'Imprimante cuisine',
                'station_id' => $station->id,
                'driver' => 'escpos',
                'connection' => 'socket://127.0.0.1:9100',
                'paper_size' => '80mm',
                'is_active' => true,
            ])
            ->assertRedirect();

        $this->assertSame(1, DB::table('printers')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('establishment_id', $scenario['plateau']->id)
            ->where('station_id', $station->id)
            ->count());

        foreach (['station.created', 'printer.created'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')
                ->where('action', $action)
                ->where('tenant_id', $scenario['tenant']->id)
                ->count());
        }
    }

    public function test_a_station_from_another_tenant_cannot_be_updated(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        $foreignId = DB::table('preparation_stations')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'code' => 'BAR',
            'name' => 'Bar externe',
            'kind' => 'bar',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($scenario['manager'])
            ->put('/settings/stations/'.$foreignId, [
                'name' => 'Bar modifié',
                'code' => 'BAR',
                'kind' => 'bar',
                'is_active' => true,
            ])
            ->assertNotFound();

        $this->assertSame('Bar externe', DB::table('preparation_stations')
            ->where('id', $foreignId)
            ->value('name'));
    }

    public function test_cashier_cannot_create_a_printer(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])
            ->post('/settings/printers', [
                'name' => 'Ticket',
                'driver' => 'escpos',
                'paper_size' => '80mm',
                'is_active' => true,
            ])
            ->assertStatus(403);

        $this->assertSame(0, DB::table('printers')->count());
    }
}
