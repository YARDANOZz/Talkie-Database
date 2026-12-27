<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TalkieMigrationResilienceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        try {
            $this->artisan('migrate:fresh')->assertExitCode(0);
        } finally {
            parent::tearDown();
        }
    }

    public function test_repost_migration_resumes_partial_baseline_without_overwriting_valid_values(): void
    {
        Schema::dropIfExists('menfess_reposts');
        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->dropColumn('legacy_repost_count');
        });

        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->unsignedInteger('legacy_repost_count')->nullable()->after('repost_count');
        });

        $now = now();
        DB::table('menfess_posts')->insert([
            [
                'id' => 'post_partial_null',
                'author_name' => 'Legacy A',
                'author_handle' => 'legacy_a',
                'content' => 'Belum tersalin',
                'repost_count' => 7,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'post_partial_valid',
                'author_name' => 'Legacy B',
                'author_handle' => 'legacy_b',
                'content' => 'Sudah tersalin',
                'repost_count' => 11,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'post_partial_valid_zero',
                'author_name' => 'Legacy C',
                'author_handle' => 'legacy_c',
                'content' => 'Baseline nol valid',
                'repost_count' => 4,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('menfess_posts')->where('id', 'post_partial_valid')->update(['legacy_repost_count' => 3]);
        DB::table('menfess_posts')->where('id', 'post_partial_valid_zero')->update(['legacy_repost_count' => 0]);

        $migration = require database_path('migrations/2026_12_25_000001_create_menfess_reposts_table.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable('menfess_reposts'));
        $this->assertSame(7, (int) DB::table('menfess_posts')->where('id', 'post_partial_null')->value('legacy_repost_count'));
        $this->assertSame(3, (int) DB::table('menfess_posts')->where('id', 'post_partial_valid')->value('legacy_repost_count'));
        $this->assertSame(0, (int) DB::table('menfess_posts')->where('id', 'post_partial_valid_zero')->value('legacy_repost_count'));

        $column = collect(Schema::getColumns('menfess_posts'))->firstWhere('name', 'legacy_repost_count');
        $this->assertFalse((bool) $column['nullable']);
        $this->assertEquals(0, $column['default']);

        DB::table('menfess_posts')->update(['repost_count' => 99]);
        $migration->up();

        $this->assertSame(7, (int) DB::table('menfess_posts')->where('id', 'post_partial_null')->value('legacy_repost_count'));
        $this->assertSame(3, (int) DB::table('menfess_posts')->where('id', 'post_partial_valid')->value('legacy_repost_count'));
        $this->assertSame(0, (int) DB::table('menfess_posts')->where('id', 'post_partial_valid_zero')->value('legacy_repost_count'));
    }

    public function test_interaction_migration_resumes_partial_like_baselines_without_overwriting_valid_values(): void
    {
        Schema::dropIfExists('menfess_comment_likes');
        Schema::dropIfExists('menfess_post_saves');
        Schema::dropIfExists('menfess_post_likes');

        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->dropColumn('legacy_likes_count');
        });
        Schema::table('menfess_comments', function (Blueprint $table) {
            $table->dropColumn('legacy_likes_count');
        });

        $now = now();
        DB::table('menfess_posts')->insert([
            [
                'id' => 'post_likes_null',
                'author_name' => 'Legacy A',
                'author_handle' => 'legacy_a',
                'content' => 'Belum tersalin',
                'likes_count' => 5,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'post_likes_valid',
                'author_name' => 'Legacy B',
                'author_handle' => 'legacy_b',
                'content' => 'Sudah tersalin',
                'likes_count' => 8,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'post_likes_zero',
                'author_name' => 'Legacy C',
                'author_handle' => 'legacy_c',
                'content' => 'Baseline nol valid',
                'likes_count' => 6,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('menfess_comments')->insert([
            [
                'id' => 'comment_likes_null',
                'post_id' => 'post_likes_null',
                'author_name' => 'Legacy A',
                'text' => 'Belum tersalin',
                'likes_count' => 4,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'comment_likes_valid',
                'post_id' => 'post_likes_null',
                'author_name' => 'Legacy B',
                'text' => 'Sudah tersalin',
                'likes_count' => 7,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::table('menfess_posts', function (Blueprint $table) {
            $table->unsignedInteger('legacy_likes_count')->nullable()->after('likes_count');
        });
        Schema::table('menfess_comments', function (Blueprint $table) {
            $table->unsignedInteger('legacy_likes_count')->nullable()->after('likes_count');
        });

        DB::table('menfess_posts')->where('id', 'post_likes_valid')->update(['legacy_likes_count' => 2]);
        DB::table('menfess_posts')->where('id', 'post_likes_zero')->update(['legacy_likes_count' => 0]);
        DB::table('menfess_comments')->where('id', 'comment_likes_valid')->update(['legacy_likes_count' => 1]);

        $migration = require database_path('migrations/2026_12_25_000002_create_per_user_interaction_tables.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable('menfess_post_likes'));
        $this->assertTrue(Schema::hasTable('menfess_post_saves'));
        $this->assertTrue(Schema::hasTable('menfess_comment_likes'));

        $this->assertSame(5, (int) DB::table('menfess_posts')->where('id', 'post_likes_null')->value('legacy_likes_count'));
        $this->assertSame(2, (int) DB::table('menfess_posts')->where('id', 'post_likes_valid')->value('legacy_likes_count'));
        $this->assertSame(0, (int) DB::table('menfess_posts')->where('id', 'post_likes_zero')->value('legacy_likes_count'));
        $this->assertSame(4, (int) DB::table('menfess_comments')->where('id', 'comment_likes_null')->value('legacy_likes_count'));
        $this->assertSame(1, (int) DB::table('menfess_comments')->where('id', 'comment_likes_valid')->value('legacy_likes_count'));

        $postColumn = collect(Schema::getColumns('menfess_posts'))->firstWhere('name', 'legacy_likes_count');
        $commentColumn = collect(Schema::getColumns('menfess_comments'))->firstWhere('name', 'legacy_likes_count');
        $this->assertFalse((bool) $postColumn['nullable']);
        $this->assertEquals(0, $postColumn['default']);
        $this->assertFalse((bool) $commentColumn['nullable']);
        $this->assertEquals(0, $commentColumn['default']);

        DB::table('menfess_posts')->update(['likes_count' => 99]);
        DB::table('menfess_comments')->update(['likes_count' => 99]);
        $migration->up();

        $this->assertSame(5, (int) DB::table('menfess_posts')->where('id', 'post_likes_null')->value('legacy_likes_count'));
        $this->assertSame(2, (int) DB::table('menfess_posts')->where('id', 'post_likes_valid')->value('legacy_likes_count'));
        $this->assertSame(0, (int) DB::table('menfess_posts')->where('id', 'post_likes_zero')->value('legacy_likes_count'));
        $this->assertSame(4, (int) DB::table('menfess_comments')->where('id', 'comment_likes_null')->value('legacy_likes_count'));
        $this->assertSame(1, (int) DB::table('menfess_comments')->where('id', 'comment_likes_valid')->value('legacy_likes_count'));
    }
}
