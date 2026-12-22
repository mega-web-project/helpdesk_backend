<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class TestUsersSeeder extends Seeder
{
    /**
     * Seed sample users for local testing.
     */
    public function run(): void
    {
        $now = now();

        $users = [
            [
                'name' => 'Alice Admin',
                'email' => 'admin@example.com',
                'password' => 'Password123!',
                'job_title' => 'Administrator',
                'role' => 'admin',
                'department_code' => 'administration',
                'location' => 'Head Office',
            ],
            [
                'name' => 'Tina Tech',
                'email' => 'it@example.com',
                'password' => 'Password123!',
                'job_title' => 'IT Support Technician',
                'role' => 'technician',
                'department_code' => 'it',
                'location' => 'Main Office',
            ],
            [
                'name' => 'Manny Manager',
                'email' => 'it-manager@example.com',
                'password' => 'Password123!',
                'job_title' => 'IT Manager',
                'role' => 'it_manager',
                'department_code' => 'it',
                'location' => 'Main Office',
            ],
            [
                'name' => 'Paul User',
                'email' => 'user@example.com',
                'password' => 'Password123!',
                'job_title' => 'Staff Member',
                'role' => 'employee',
                'department_code' => 'finance',
                'location' => 'Branch Office',
            ],
        ];

        $generatedCredentials = [];

        foreach ($users as $data) {
            $generatedCredentials[] = [
                'email' => $data['email'],
                'password' => $data['password'],
            ];

            $user = User::query()->updateOrCreate(
                ['email' => $data['email']],
                [
                    'name' => $data['name'],
                    'password' => Hash::make($data['password']),
                    'email_verified_at' => $now,
                ]
            );

            $departmentId = Department::query()
                ->where('code', $data['department_code'])
                ->value('id');

            Profile::query()->updateOrCreate(
                ['user_id' => $user->getKey()],
                [
                    'full_name' => $data['name'],
                    'email' => $user->email,
                    'job_title' => $data['job_title'],
                    'phone' => null,
                    'department_id' => $departmentId,
                    'avatar_path' => null,
                    'location' => $data['location'],
                ]
            );

            UserRole::query()->updateOrCreate(
                [
                    'user_id' => $user->getKey(),
                    'role' => $data['role'],
                ],
                []
            );
        }

        if ($this->command) {
            $this->command->info('Test users seeded:');

            foreach ($generatedCredentials as $credentials) {
                $this->command->line(sprintf('- %s / %s', $credentials['email'], $credentials['password']));
            }
        }
    }
}






