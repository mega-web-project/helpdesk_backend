<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DepartmentSeeder extends Seeder
{
    /**
     * Seed the application's departments.
     */
    public function run(): void
    {
        $now = now();

        $departments = [
            ['name' => 'Information Technology', 'code' => 'it'],
            ['name' => 'Human Resources', 'code' => 'hr'],
            ['name' => 'Finance', 'code' => 'finance'],
            ['name' => 'Operations', 'code' => 'operations'],
            ['name' => 'Procurement', 'code' => 'procurement'],
            ['name' => 'Sales and Marketing', 'code' => 'sales-marketing'],
            ['name' => 'Production', 'code' => 'production'],
            ['name' => 'Warehouse', 'code' => 'warehouse'],
            ['name' => 'Logistics', 'code' => 'logistics'],
            ['name' => 'Administration', 'code' => 'administration'],
        ];

        DB::table('departments')->upsert(
            array_map(static fn (array $department) => [
                'id' => (string) Str::uuid(),
                'name' => $department['name'],
                'code' => $department['code'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $departments),
            ['code'],
            ['name', 'updated_at'],
        );
    }
}