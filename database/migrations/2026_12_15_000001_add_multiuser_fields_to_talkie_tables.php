<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->string('user_email')->nullable()->after('talkie_user_id')->index();
        });

        Schema::table('menfess_comments', function (Blueprint $table) {
            $table->string('user_email')->nullable()->after('parent_id')->index();
        });

        Schema::table('chat_rooms', function (Blueprint $table) {
            $table->string('creator_email')->nullable()->after('id')->index();
            $table->string('recipient_email')->nullable()->after('creator_email')->index();
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('sender_email')->nullable()->after('chat_room_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn('sender_email');
        });

        Schema::table('chat_rooms', function (Blueprint $table) {
            $table->dropColumn(['creator_email', 'recipient_email']);
        });

        Schema::table('menfess_comments', function (Blueprint $table) {
            $table->dropColumn('user_email');
        });

        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->dropColumn('user_email');
        });
    }
};
