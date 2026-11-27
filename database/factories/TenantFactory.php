<?php

namespace Database\Factories;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'legal_name' => $name,
            'email' => fake()->unique()->companyEmail(),
            'phone' => '+225 '.fake()->numerify('## ## ## ## ##'),
            'country_code' => 'CI',
            'currency' => 'XOF',
            'timezone' => 'Africa/Abidjan',
            'locale' => 'fr',
            'status' => TenantStatus::Active->value,
            'plan_code' => 'pro',
            'trial_ends_at' => now()->addDays(14),
        ];
    }

    public function trial(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => TenantStatus::Trial->value,
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => TenantStatus::Suspended->value,
        ]);
    }
}
