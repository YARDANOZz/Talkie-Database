<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('menfess_posts', 'legacy_likes_count')) {
            Schema::table('menfess_posts', function (Blueprint $table) {
                $table->unsignedInteger('legacy_likes_count')->nullable()->after('likes_count');
            });
        }

        DB::table('menfess_posts')
            ->whereNull('legacy_likes_count')
            ->update([
                'legacy_likes_count' => DB::raw('likes_count'),
            ]);

        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->unsignedInteger('legacy_likes_count')->default(0)->nullable(false)->change();
        });

        if (! Schema::hasColumn('menfess_comments', 'legacy_likes_count')) {
            Schema::table('menfess_comments', function (Blueprint $table) {
                $table->unsignedInteger('legacy_likes_count')->nullable()->after('likes_count');
            });
        }

        DB::table('menfess_comments')
            ->whereNull('legacy_likes_count')
            ->update([
                'legacy_likes_count' => DB::raw('likes_count'),
            ]);

        Schema::table('menfess_comments', function (Blueprint $table) {
            $table->unsignedInteger('legacy_likes_count')->default(0)->nullable(false)->change();
        });

        if (! Schema::hasTable('menfess_post_likes')) {
            Schema::create('menfess_post_likes', function (Blueprint $table) {
                $table->id();
                $table->string('post_id');
                $table->string('user_id', 128);
                $table->timestamps();
                $table->unique(['post_id', 'user_id'], 'menfess_post_likes_unique');
                $table->index('user_id');
                $table->foreign('post_id')->references('id')->on('menfess_posts')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('menfess_post_saves')) {
            Schema::create('menfess_post_saves', function (Blueprint $table) {
                $table->id();
                $table->string('post_id');
                $table->string('user_id', 128);
                $table->timestamps();
                $table->unique(['post_id', 'user_id'], 'menfess_post_saves_unique');
                $table->index('user_id');
                $table->foreign('post_id')->references('id')->on('menfess_posts')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('menfess_comment_likes')) {
            Schema::create('menfess_comment_likes', function (Blueprint $table) {
                $table->id();
                $table->string('comment_id');
                $table->string('user_id', 128);
                $table->timestamps();
                $table->unique(['comment_id', 'user_id'], 'menfess_comment_likes_unique');
                $table->index('user_id');
                $table->foreign('comment_id')->references('id')->on('menfess_comments')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('menfess_comment_likes');
        Schema::dropIfExists('menfess_post_saves');
        Schema::dropIfExists('menfess_post_likes');

        if (Schema::hasColumn('menfess_comments', 'legacy_likes_count')) {
            Schema::table('menfess_comments', function (Blueprint $table) {
                $table->dropColumn('legacy_likes_count');
            });
        }

        if (Schema::hasColumn('menfess_posts', 'legacy_likes_count')) {
            Schema::table('menfess_posts', function (Blueprint $table) {
                $table->dropColumn('legacy_likes_count');
            });
        }
    }
};
