<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('talkie_users', function (Blueprint $table) {
            $table->id();
            $table->string('firebase_uid')->nullable()->unique();
            $table->string('email')->unique();
            $table->string('handle')->nullable();
            $table->string('display_name')->nullable();
            $table->string('campus_short_name')->default('Unimal');
            $table->string('campus_full_name')->default('Universitas Malikussaleh');
            $table->string('angkatan', 10)->default('25');
            $table->string('nim_masked', 30)->default('250121***');
            $table->string('role_label')->default("Mahasiswa Unimal '25");
            $table->string('status', 20)->default('active');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('menfess_posts', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('talkie_user_id')->nullable()->constrained('talkie_users')->nullOnDelete();
            $table->string('author_name');
            $table->string('author_handle');
            $table->string('time_ago')->default('Baru saja');
            $table->string('target_title')->nullable();
            $table->text('content');
            $table->string('tag')->default('#Curhat');
            $table->string('category')->default('Curhat');
            $table->string('base_type')->default('Base Talkie (-Ikie!)');
            $table->boolean('is_anonymous')->default(true);
            $table->boolean('allow_comments')->default(true);
            $table->unsignedInteger('likes_count')->default(0);
            $table->boolean('is_liked')->default(false);
            $table->unsignedInteger('replies_count')->default(0);
            $table->unsignedInteger('repost_count')->default(0);
            $table->boolean('is_reposted')->default(false);
            $table->boolean('is_saved')->default(false);
            $table->boolean('is_user_post')->default(false);
            $table->string('image_path')->nullable();
            $table->string('video_path')->nullable();
            $table->string('music_title')->nullable();
            $table->string('liked_by_text')->nullable();
            $table->string('hashtag')->nullable();
            $table->string('status', 20)->default('published');
            $table->timestamps();
        });

        Schema::create('menfess_comments', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('post_id');
            $table->string('parent_id')->nullable();
            $table->string('author_name');
            $table->string('time_ago')->default('Baru saja');
            $table->text('text');
            $table->unsignedInteger('likes_count')->default(0);
            $table->boolean('is_liked')->default(false);
            $table->string('avatar_initials', 10)->nullable();
            $table->string('avatar_bg_color', 20)->default('#1E3A8A');
            $table->string('reply_to_user')->nullable();
            $table->string('image_path')->nullable();
            $table->timestamps();

            $table->foreign('post_id')->references('id')->on('menfess_posts')->cascadeOnDelete();
            $table->index('parent_id');
        });

        Schema::create('chat_rooms', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('tag')->default('Curhat');
            $table->string('tag_color', 20)->default('#38BDF8');
            $table->string('avatar_text', 10)->default('AN');
            $table->string('avatar_color', 20)->default('#1E3A8A');
            $table->string('status')->default('Aktif 5 menit lalu • Enkripsi Anonim');
            $table->boolean('has_megaphone')->default(false);
            $table->boolean('has_online_dot')->default(true);
            $table->boolean('is_anonim')->default(true);
            $table->boolean('is_teman')->default(false);
            $table->unsignedInteger('unread_count')->default(0);
            $table->text('last_message');
            $table->string('last_time', 20)->default('Baru saja');
            $table->timestamps();
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('chat_room_id');
            $table->boolean('is_me')->default(true);
            $table->text('text');
            $table->string('time', 20);
            $table->string('type', 20)->default('text');
            $table->string('media_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_size')->nullable();
            $table->string('duration')->nullable();
            $table->timestamps();

            $table->foreign('chat_room_id')->references('id')->on('chat_rooms')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_rooms');
        Schema::dropIfExists('menfess_comments');
        Schema::dropIfExists('menfess_posts');
        Schema::dropIfExists('talkie_users');
    }
};
