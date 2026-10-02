<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class AdminUserSeeder extends Seeder
{
    /**
     * Create the initial administrator account.
     */
    public function run(): void
    {
        User::firstOrCreate(
            ['email' => 'admin@local.test'],
            [
                'name' => 'Administrator',
                'email_verified_at' => now(),
                'password' => 'password',
                'role' => User::ROLE_ADMIN,
            ],
        );
    }
}
