<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('talkie_users', function (Blueprint $table) {
            $table->string('bio', 255)->nullable()->after('display_name');
            $table->string('avatar_url', 255)->nullable()->after('bio');
        });
    }

    public function down(): void
    {
        Schema::table('talkie_users', function (Blueprint $table) {
            $table->dropColumn(['bio', 'avatar_url']);
        });
    }
};
