<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $sort = 0;

        foreach (config('permissions', []) as $module => $permissions) {
            foreach ($permissions as $slug => [$name, $description]) {
                $sort += 10;

                Permission::query()->updateOrCreate(
                    ['slug' => $slug],
                    [
                        'name' => $name,
                        'module' => $module,
                        'description' => $description,
                        'sort_order' => $sort,
                    ],
                );
            }
        }
    }
}
