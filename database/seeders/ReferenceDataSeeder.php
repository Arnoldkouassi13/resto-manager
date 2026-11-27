<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedCurrencies();
        $this->seedCountries();
        $this->seedTimezones();
        $this->seedExchangeRates();
        $this->seedUnits();
        $this->seedUnitConversions();
        $this->seedTaxRates();
        $this->seedPlans();
    }

    private function seedCurrencies(): void
    {
        foreach ([
            ['code' => 'XOF', 'name' => 'Franc CFA BCEAO', 'symbol' => 'FCFA', 'exponent' => 0],
            ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'exponent' => 2],
            ['code' => 'USD', 'name' => 'Dollar américain', 'symbol' => '$', 'exponent' => 2],
        ] as $currency) {
            DB::table('currencies')->updateOrInsert(
                ['code' => $currency['code']],
                $currency + $this->timestamps(),
            );
        }
    }

    private function seedCountries(): void
    {
        foreach ([
            ['code' => 'CI', 'name' => "Côte d'Ivoire", 'currency_code' => 'XOF', 'timezone' => 'Africa/Abidjan'],
            ['code' => 'BF', 'name' => 'Burkina Faso', 'currency_code' => 'XOF', 'timezone' => 'Africa/Ouagadougou'],
            ['code' => 'ML', 'name' => 'Mali', 'currency_code' => 'XOF', 'timezone' => 'Africa/Bamako'],
            ['code' => 'NE', 'name' => 'Niger', 'currency_code' => 'XOF', 'timezone' => 'Africa/Niamey'],
            ['code' => 'SN', 'name' => 'Sénégal', 'currency_code' => 'XOF', 'timezone' => 'Africa/Dakar'],
            ['code' => 'TG', 'name' => 'Togo', 'currency_code' => 'XOF', 'timezone' => 'Africa/Lome'],
        ] as $country) {
            DB::table('countries')->updateOrInsert(
                ['code' => $country['code']],
                $country + $this->timestamps(),
            );
        }
    }

    private function seedTimezones(): void
    {
        foreach ([
            ['name' => 'Africa/Abidjan', 'label' => 'Abidjan (UTC+00:00)', 'utc_offset_minutes' => 0],
            ['name' => 'Africa/Ouagadougou', 'label' => 'Ouagadougou (UTC+00:00)', 'utc_offset_minutes' => 0],
            ['name' => 'Africa/Bamako', 'label' => 'Bamako (UTC+00:00)', 'utc_offset_minutes' => 0],
            ['name' => 'Africa/Niamey', 'label' => 'Niamey (UTC+00:00)', 'utc_offset_minutes' => 0],
            ['name' => 'Africa/Dakar', 'label' => 'Dakar (UTC+00:00)', 'utc_offset_minutes' => 0],
            ['name' => 'Africa/Lome', 'label' => 'Lomé (UTC+00:00)', 'utc_offset_minutes' => 0],
            ['name' => 'UTC', 'label' => 'Temps universel coordonné (UTC+00:00)', 'utc_offset_minutes' => 0],
        ] as $timezone) {
            DB::table('timezones')->updateOrInsert(
                ['name' => $timezone['name']],
                $timezone + $this->timestamps(),
            );
        }
    }

    private function seedExchangeRates(): void
    {
        $eur = (int) DB::table('currencies')->where('code', 'EUR')->value('id');
        $xof = (int) DB::table('currencies')->where('code', 'XOF')->value('id');

        DB::table('exchange_rates')->updateOrInsert(
            [
                'from_currency_id' => $eur,
                'to_currency_id' => $xof,
                'effective_at' => '1999-01-01',
            ],
            [
                'rate' => '655.95700000',
                'source' => 'Parité officielle BCEAO',
            ] + $this->timestamps(),
        );
    }

    private function seedUnits(): void
    {
        foreach ([
            ['code' => 'PC', 'name' => 'Pièce', 'dimension' => 'quantity', 'decimals' => 0],
            ['code' => 'KG', 'name' => 'Kilogramme', 'dimension' => 'mass', 'decimals' => 3],
            ['code' => 'G', 'name' => 'Gramme', 'dimension' => 'mass', 'decimals' => 3],
            ['code' => 'L', 'name' => 'Litre', 'dimension' => 'volume', 'decimals' => 3],
            ['code' => 'ML', 'name' => 'Millilitre', 'dimension' => 'volume', 'decimals' => 3],
            ['code' => 'H', 'name' => 'Heure', 'dimension' => 'time', 'decimals' => 2],
        ] as $unit) {
            DB::table('units')->updateOrInsert(
                ['code' => $unit['code']],
                $unit + $this->timestamps(),
            );
        }
    }

    private function seedUnitConversions(): void
    {
        foreach ([
            ['KG', 'G', '1000.00000000'],
            ['G', 'KG', '0.00100000'],
            ['L', 'ML', '1000.00000000'],
            ['ML', 'L', '0.00100000'],
        ] as [$from, $to, $factor]) {
            DB::table('unit_conversions')->updateOrInsert(
                [
                    'from_unit_id' => $this->unitId($from),
                    'to_unit_id' => $this->unitId($to),
                ],
                ['factor' => $factor] + $this->timestamps(),
            );
        }
    }

    private function seedTaxRates(): void
    {
        foreach ([
            [
                'code' => 'TVA_NORMAL',
                'name' => 'TVA taux normal',
                'percentage' => '18.00',
                'is_default' => true,
            ],
            [
                'code' => 'TVA_REDUIT',
                'name' => 'TVA taux réduit',
                'percentage' => '9.00',
                'is_default' => false,
            ],
        ] as $taxRate) {
            DB::table('tax_rates')->updateOrInsert(
                ['country_code' => 'CI', 'code' => $taxRate['code']],
                $taxRate + $this->timestamps(),
            );
        }
    }

    private function seedPlans(): void
    {
        foreach (config('resto.plans', []) as $code => $definition) {
            DB::table('plans')->updateOrInsert(
                ['code' => $code],
                [
                    'name' => $definition['label'],
                    'max_establishments' => $definition['max_establishments'],
                    'max_users' => $definition['max_users'],
                    'offline_sales' => $definition['offline_sales'],
                ] + $this->timestamps(),
            );
        }
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }

    /**
     * @return array<string, Carbon>
     */
    private function timestamps(): array
    {
        $now = now();

        return [
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
