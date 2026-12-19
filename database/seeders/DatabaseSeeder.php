<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $email = env('POS_ADMIN_EMAIL');
        $password = env('POS_ADMIN_PASSWORD');

        if ($email && $password) {
            User::updateOrCreate(
                ['email' => $email],
                [
                    'name' => env('POS_ADMIN_NAME', 'Administrator'),
                    'password' => Hash::make($password),
                    'role' => 'admin',
                ]
            );
        }
    }
}
