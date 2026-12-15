<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Hanya seed akun admin dashboard; seluruh menfess & pesan dibuat murni oleh user.
        User::updateOrCreate(
            ['email' => 'admin@talkie.ac.id'],
            [
                'name' => 'Admin Talkie',
                'password' => Hash::make('password'),
            ]
        );
    }
}
