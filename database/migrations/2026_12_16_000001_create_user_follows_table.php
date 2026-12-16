<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_follows', function (Blueprint $table) {
            $table->id();
            $table->string('follower_email')->index();
            $table->string('following_email')->index();
            $table->timestamps();

            $table->unique(['follower_email', 'following_email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_follows');
    }
};
