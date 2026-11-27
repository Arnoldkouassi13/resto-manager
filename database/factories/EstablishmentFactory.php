<?php

namespace Database\Factories;

use App\Enums\EstablishmentType;
use App\Models\Establishment;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Establishment>
 */
class EstablishmentFactory extends Factory
{
    protected $model = Establishment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->city().' '.fake()->randomElement(['Plateau', 'Cocody', 'Marcory', 'Yopougon']);

        return [
            'tenant_id' => Tenant::factory(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'code' => 'ET-'.Str::upper(Str::random(6)),
            'type' => EstablishmentType::Restaurant->value,
            'address' => fake()->streetAddress(),
            'city' => 'Abidjan',
            'country_code' => 'CI',
            'phone' => '+225 '.fake()->numerify('## ## ## ## ##'),
            'email' => fake()->unique()->companyEmail(),
            'timezone' => 'Africa/Abidjan',
            'currency' => 'XOF',
            'is_active' => true,
            'opened_at' => now()->subMonths(6),
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
