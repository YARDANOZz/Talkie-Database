<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menfess_reposts')) {
            Schema::create('menfess_reposts', function (Blueprint $table) {
                $table->id();
                $table->string('post_id');
                $table->string('user_email')->index();
                $table->string('privacy', 20)->default('everyone');
                $table->timestamps();

                $table->unique(['post_id', 'user_email']);
                $table->foreign('post_id')->references('id')->on('menfess_posts')->cascadeOnDelete();
            });
        }

        if (! Schema::hasColumn('menfess_posts', 'legacy_repost_count')) {
            Schema::table('menfess_posts', function (Blueprint $table) {
                $table->unsignedInteger('legacy_repost_count')->nullable()->after('repost_count');
            });
        }

        // Nullable sampai baseline tersalin: rerun hanya mengisi baris NULL dan tidak menimpa nilai legacy valid.
        DB::table('menfess_posts')
            ->whereNull('legacy_repost_count')
            ->update([
                'legacy_repost_count' => DB::raw('repost_count'),
            ]);

        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->unsignedInteger('legacy_repost_count')->default(0)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('menfess_posts', 'legacy_repost_count')) {
            Schema::table('menfess_posts', function (Blueprint $table) {
                $table->dropColumn('legacy_repost_count');
            });
        }

        Schema::dropIfExists('menfess_reposts');
    }
};
