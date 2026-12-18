<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('talkie_users', function (Blueprint $table) {
            $table->string('fcm_token', 512)->nullable()->after('avatar_url');
            $table->string('fcm_platform', 30)->nullable()->after('fcm_token');
        });

        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('recipient_email')->index();
            $table->string('actor_email')->nullable()->index();
            $table->string('actor_name');
            $table->string('actor_avatar_url')->nullable();
            $table->string('type', 40)->index(); // message, friend_post, like, comment, follow, follow_back
            $table->string('title');
            $table->text('body');
            $table->string('related_post_id')->nullable();
            $table->string('related_chat_id')->nullable();
            $table->boolean('is_read')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');

        Schema::table('talkie_users', function (Blueprint $table) {
            $table->dropColumn(['fcm_token', 'fcm_platform']);
        });
    }
};
