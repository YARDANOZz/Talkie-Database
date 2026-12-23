<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    public function up(): void
    {
        if (! User::where('email', 'admin@talkie.ac.id')->exists()) {
            User::create([
                'name' => 'Admin Talkie',
                'email' => 'admin@talkie.ac.id',
                'password' => Hash::make('password'),
            ]);
        }
    }

    public function down(): void
    {
        // Keep admin account intact on rollback
    }
};
