<?php

namespace Tests\Feature;

use App\Models\MenfessComment;
use App\Models\MenfessPost;
use App\Models\MenfessRepost;
use App\Models\TalkieUser;
use App\Models\UserFollow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TalkieContentPrivacySecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_post_delete_requires_authentication_and_owner(): void
    {
        $owner = $this->createTalkieUser('uid-post-owner', 'owner.post.250121001@unimal.ac.id');
        $other = $this->createTalkieUser('uid-post-other', 'other.post.250121002@unimal.ac.id');

        $postId = $this->createPostViaApi($owner, 'uid-post-owner', 'post_owner_delete');
        $this->withFirebaseToken('uid-post-other', $other->email);
        $this->postJson("/api/menfess/{$postId}/comments", [
            'id' => 'comment_other_delete',
            'user_email' => $other->email,
            'author_name' => 'Other',
            'text' => 'Komentar orang lain',
        ])->assertCreated();
        $this->postJson("/api/menfess/{$postId}/repost", [
            'action' => 'repost',
            'privacy' => 'everyone',
        ])->assertOk();

        $this->deleteJson("/api/menfess/{$postId}")
            ->assertForbidden()
            ->assertJsonStructure(['message']);
        $this->assertDatabaseHas('menfess_posts', ['id' => $postId]);
        $this->assertDatabaseHas('menfess_comments', ['id' => 'comment_other_delete']);
        $this->assertDatabaseHas('menfess_reposts', ['post_id' => $postId, 'user_email' => $other->email]);

        $this->withFirebaseToken('uid-post-owner', $owner->email);
        $this->deleteJson("/api/menfess/{$postId}")
            ->assertOk()
            ->assertJsonPath('status', 'deleted')
            ->assertJsonPath('id', $postId)
            ->assertJsonPath('deleted_comments', 1);

        $this->assertDatabaseMissing('menfess_posts', ['id' => $postId]);
        $this->assertDatabaseMissing('menfess_comments', ['id' => 'comment_other_delete']);
        $this->assertDatabaseMissing('menfess_reposts', ['post_id' => $postId]);

        $this->deleteJson("/api/menfess/{$postId}")->assertNotFound();
    }

    public function test_comment_edit_and_delete_enforce_ownership_and_cleanup_replies(): void
    {
        $owner = $this->createTalkieUser('uid-comment-owner', 'owner.comment.250121001@unimal.ac.id');
        $other = $this->createTalkieUser('uid-comment-other', 'other.comment.250121002@unimal.ac.id');
        $postId = $this->createPostViaApi($owner, 'uid-comment-owner', 'post_comment_owner');

        $this->postJson("/api/menfess/{$postId}/comments", [
            'id' => 'comment_root_a',
            'user_email' => $owner->email,
            'author_name' => 'Owner',
            'text' => 'Komentar awal',
        ])->assertCreated();

        $this->withFirebaseToken('uid-comment-other', $other->email);
        $this->postJson("/api/menfess/{$postId}/comments", [
            'id' => 'comment_reply_b',
            'parent_id' => 'comment_root_a',
            'user_email' => $other->email,
            'author_name' => 'Other',
            'text' => 'Balasan',
        ])->assertCreated();
        $this->postJson("/api/menfess/{$postId}/comments", [
            'id' => 'comment_other_own',
            'user_email' => $other->email,
            'author_name' => 'Other',
            'text' => 'Komentar lain',
        ])->assertCreated();

        $this->assertSame(3, MenfessPost::findOrFail($postId)->replies_count);

        $this->putJson('/api/comments/comment_root_a', ['text' => 'Dibajak'])->assertForbidden();
        $this->deleteJson('/api/comments/comment_root_a')->assertForbidden();
        $this->assertDatabaseHas('menfess_comments', ['id' => 'comment_root_a', 'text' => 'Komentar awal']);

        $this->withFirebaseToken('uid-comment-owner', $owner->email);
        $this->putJson('/api/comments/comment_root_a', ['text' => 'Komentar diedit'])
            ->assertOk()
            ->assertJsonPath('status', 'updated')
            ->assertJsonPath('data.text', 'Komentar diedit')
            ->assertJsonPath('data.is_owner', true);
        $this->assertDatabaseHas('menfess_comments', ['id' => 'comment_root_a', 'text' => 'Komentar diedit']);

        $this->putJson('/api/comments/comment_root_a', ['text' => '  '])->assertUnprocessable();

        $this->withFirebaseToken('uid-comment-other', $other->email);
        $this->putJson('/api/comments/comment_other_own', [
            'text' => 'Balasan diedit',
            'user_email' => $owner->email,
        ])->assertForbidden();

        $this->withFirebaseToken('uid-comment-owner', $owner->email);
        $this->deleteJson('/api/comments/comment_root_a')
            ->assertOk()
            ->assertJsonPath('status', 'deleted')
            ->assertJsonPath('deleted_count', 2)
            ->assertJsonPath('replies_count', 1);

        $this->assertDatabaseMissing('menfess_comments', ['id' => 'comment_root_a']);
        $this->assertDatabaseMissing('menfess_comments', ['id' => 'comment_reply_b']);
        $this->assertDatabaseHas('menfess_comments', ['id' => 'comment_other_own']);
        $this->assertSame(1, MenfessPost::findOrFail($postId)->replies_count);

        $this->withFirebaseToken('uid-comment-other', $other->email);
        $this->deleteJson('/api/comments/comment_other_own')
            ->assertOk()
            ->assertJsonPath('deleted_count', 1)
            ->assertJsonPath('replies_count', 0);
        $this->assertSame(0, MenfessPost::findOrFail($postId)->replies_count);
    }

    public function test_repost_privacy_visibility_counts_and_immediate_changes(): void
    {
        $owner = $this->createTalkieUser('uid-repost-owner', 'owner.repost.250121001@unimal.ac.id');
        $reposter = $this->createTalkieUser('uid-reposter', 'reposter.250121002@unimal.ac.id');
        $friend = $this->createTalkieUser('uid-repost-friend', 'friend.repost.250121003@unimal.ac.id');
        $stranger = $this->createTalkieUser('uid-repost-stranger', 'stranger.repost.250121004@unimal.ac.id');

        $postId = $this->createPostViaApi($owner, 'uid-repost-owner', 'post_repost_privacy', false);
        $this->makeFriends($reposter, 'uid-reposter', $friend, 'uid-repost-friend');

        $this->withFirebaseToken('uid-reposter', $reposter->email);
        $this->postJson("/api/menfess/{$postId}/repost", [
            'action' => 'repost',
            'privacy' => 'only_me',
            'user_email' => $reposter->email,
            'repost_count' => 999,
        ])->assertOk()
            ->assertJsonPath('is_reposted', true)
            ->assertJsonPath('repost_privacy', 'only_me')
            ->assertJsonPath('repost_count', 1);

        $row = MenfessRepost::where('post_id', $postId)->where('user_email', $reposter->email)->firstOrFail();
        $this->assertSame('only_me', $row->privacy);

        // Hanya Saya: owner repost melihat aktivitas; teman, orang asing, dan pemilik postingan asli tidak.
        $this->assertRepostVisibility($postId, $reposter, 'uid-reposter', 1, true, 'only_me', true);
        $this->assertRepostVisibility($postId, $friend, 'uid-repost-friend', 0, false, null, false);
        $this->assertRepostVisibility($postId, $stranger, 'uid-repost-stranger', 0, false, null, false);
        $this->assertRepostVisibility($postId, $owner, 'uid-repost-owner', 0, false, null, false);

        // Postingan asli tetap terlihat di feed, detail, dan profil pemilik asli.
        $this->withFirebaseToken('uid-repost-stranger', $stranger->email);
        $feed = $this->getJson('/api/menfess')->assertOk();
        $this->assertNotNull($this->findPost($feed->json('data'), $postId));
        $this->getJson("/api/menfess/{$postId}")->assertOk()->assertJsonPath('data.id', $postId);
        $ownerDetail = $this->getJson('/api/users/detail?email=' . urlencode($owner->email))->assertOk();
        $this->assertNotNull($this->findPost($ownerDetail->json('posts'), $postId));
        $reposterDetail = $this->getJson('/api/users/detail?email=' . urlencode($reposter->email))->assertOk();
        $this->assertCount(0, $reposterDetail->json('reposted_posts'));

        // Ubah privasi ke Teman: teman melihat, non-teman tidak.
        $this->withFirebaseToken('uid-reposter', $reposter->email);
        $this->patchJson("/api/menfess/{$postId}/repost", ['privacy' => 'friends'])
            ->assertOk()
            ->assertJsonPath('repost_privacy', 'friends')
            ->assertJsonPath('repost_count', 1);

        $this->assertRepostVisibility($postId, $reposter, 'uid-reposter', 1, true, 'friends', true);
        $this->assertRepostVisibility($postId, $friend, 'uid-repost-friend', 1, false, null, true);
        $this->assertRepostVisibility($postId, $stranger, 'uid-repost-stranger', 0, false, null, false);
        $this->assertRepostVisibility($postId, $owner, 'uid-repost-owner', 0, false, null, false);

        // Ubah privasi ke Semua Orang: semua viewer (termasuk tanpa login) melihat aktivitas repost.
        $this->withFirebaseToken('uid-reposter', $reposter->email);
        $this->patchJson("/api/menfess/{$postId}/repost", ['privacy' => 'everyone'])
            ->assertOk()
            ->assertJsonPath('repost_privacy', 'everyone')
            ->assertJsonPath('repost_count', 1);

        $this->assertRepostVisibility($postId, $friend, 'uid-repost-friend', 1, false, null, true);
        $this->assertRepostVisibility($postId, $stranger, 'uid-repost-stranger', 1, false, null, true);
        $this->assertRepostVisibility($postId, $owner, 'uid-repost-owner', 1, false, null, true);
        $this->assertRepostVisibility($postId, null, null, 1, false, null, true);

        // Kembalikan ke Hanya Saya: efek langsung terlihat.
        $this->withFirebaseToken('uid-reposter', $reposter->email);
        $this->patchJson("/api/menfess/{$postId}/repost", ['privacy' => 'only_me'])
            ->assertOk()
            ->assertJsonPath('repost_privacy', 'only_me');
        $this->assertRepostVisibility($postId, $stranger, 'uid-repost-stranger', 0, false, null, false);
        $this->assertRepostVisibility($postId, $reposter, 'uid-reposter', 1, true, 'only_me', true);

        // Pengguna lain tidak dapat mengubah privasi repost milik reposter.
        $this->withFirebaseToken('uid-repost-friend', $friend->email);
        $this->patchJson("/api/menfess/{$postId}/repost", [
            'privacy' => 'everyone',
            'user_email' => $reposter->email,
        ])->assertForbidden();
        $this->patchJson("/api/menfess/{$postId}/repost", ['privacy' => 'everyone'])->assertNotFound();
        $this->assertSame('only_me', $row->fresh()->privacy);

        // Validasi nilai privasi.
        $this->withFirebaseToken('uid-reposter', $reposter->email);
        $this->patchJson("/api/menfess/{$postId}/repost", ['privacy' => 'public'])->assertUnprocessable();

        // Unrepost menghapus aktivitas dan jumlahnya.
        $this->postJson("/api/menfess/{$postId}/repost", ['action' => 'unrepost'])
            ->assertOk()
            ->assertJsonPath('is_reposted', false)
            ->assertJsonPath('repost_privacy', null)
            ->assertJsonPath('repost_count', 0);
        $this->assertDatabaseMissing('menfess_reposts', ['post_id' => $postId, 'user_email' => $reposter->email]);
        $this->assertRepostVisibility($postId, $stranger, 'uid-repost-stranger', 0, false, null, false);
        $this->getJson("/api/menfess/{$postId}")->assertOk()->assertJsonPath('data.repost_count', 0);
    }

    public function test_legacy_repost_count_stays_public_and_private_repost_is_not_leaked(): void
    {
        $owner = $this->createTalkieUser('uid-legacy-owner', 'owner.legacy.250121001@unimal.ac.id');
        $reposter = $this->createTalkieUser('uid-legacy-reposter', 'reposter.legacy.250121002@unimal.ac.id');
        $stranger = $this->createTalkieUser('uid-legacy-stranger', 'stranger.legacy.250121003@unimal.ac.id');

        MenfessPost::create([
            'id' => 'post_legacy_repost',
            'talkie_user_id' => $owner->id,
            'user_email' => $owner->email,
            'author_name' => 'Owner',
            'author_handle' => '@owner',
            'content' => 'Postingan dengan repost lama',
            'tag' => '#Curhat',
            'category' => 'Curhat',
            'is_anonymous' => false,
            'allow_comments' => true,
            'repost_count' => 4,
            'legacy_repost_count' => 4,
            'status' => 'published',
        ]);

        $this->withFirebaseToken('uid-legacy-reposter', $reposter->email);
        $this->postJson('/api/menfess/post_legacy_repost/repost', [
            'action' => 'repost',
            'privacy' => 'only_me',
        ])->assertOk()
            ->assertJsonPath('repost_privacy', 'only_me')
            ->assertJsonPath('repost_count', 5);

        // Jumlah lama tetap publik, repost privat baru tidak menambah angka untuk viewer lain.
        $this->withFirebaseToken('uid-legacy-stranger', $stranger->email);
        $feed = $this->getJson('/api/menfess')->assertOk();
        $post = $this->findPost($feed->json('data'), 'post_legacy_repost');
        $this->assertNotNull($post);
        $this->assertSame(4, $post['repost_count']);
        $this->assertFalse($post['is_reposted']);
        $this->assertNull($post['repost_privacy']);

        $this->getJson('/api/menfess/post_legacy_repost')
            ->assertOk()
            ->assertJsonPath('data.repost_count', 4)
            ->assertJsonPath('data.is_reposted', false);

        $strangerProfile = $this->getJson('/api/users/detail?email=' . urlencode($reposter->email))->assertOk();
        $this->assertCount(0, $strangerProfile->json('reposted_posts'));

        $publicProfile = $this->getJson('/api/users/profile?email=' . urlencode($reposter->email))->assertOk();
        $this->assertArrayNotHasKey('reposted_posts', $publicProfile->json('user'));
        $this->assertStringNotContainsString('post_legacy_repost', $publicProfile->getContent());

        $this->withFirebaseToken('uid-legacy-reposter', $reposter->email);
        $feed = $this->getJson('/api/menfess')->assertOk();
        $post = $this->findPost($feed->json('data'), 'post_legacy_repost');
        $this->assertSame(5, $post['repost_count']);
        $this->assertTrue($post['is_reposted']);
        $this->assertSame('only_me', $post['repost_privacy']);

        $reposterProfile = $this->getJson('/api/users/detail?email=' . urlencode($reposter->email))->assertOk();
        $this->assertNotNull($this->findPost($reposterProfile->json('reposted_posts'), 'post_legacy_repost'));

        // Postingan asli tetap dapat diakses orang asing lewat feed, detail, dan profil pemilik.
        $this->withFirebaseToken('uid-legacy-stranger', $stranger->email);
        $this->getJson('/api/menfess/post_legacy_repost')->assertOk();
        $ownerProfile = $this->getJson('/api/users/detail?email=' . urlencode($owner->email))->assertOk();
        $this->assertNotNull($this->findPost($ownerProfile->json('posts'), 'post_legacy_repost'));
    }

    public function test_mutations_reject_spoofed_identity_and_ignore_client_counts(): void
    {
        $owner = $this->createTalkieUser('uid-spoof-owner', 'owner.spoof.250121001@unimal.ac.id');
        $attacker = $this->createTalkieUser('uid-spoof-attacker', 'attacker.spoof.250121002@unimal.ac.id');
        $postId = $this->createPostViaApi($owner, 'uid-spoof-owner', 'post_spoof_guard');

        $this->postJson("/api/menfess/{$postId}/comments", [
            'id' => 'comment_spoof_owner',
            'user_email' => $owner->email,
            'author_name' => 'Owner',
            'text' => 'Komentar owner',
        ])->assertCreated();
        $this->postJson("/api/menfess/{$postId}/repost", [
            'action' => 'repost',
            'privacy' => 'friends',
        ])->assertOk();

        $this->withFirebaseToken('uid-spoof-attacker', $attacker->email);

        $this->postJson('/api/menfess', [
            'id' => 'post_spoofed_create',
            'user_email' => $owner->email,
            'author_name' => 'Palsu',
            'author_handle' => '@palsu',
            'content' => 'Mencoba atas nama owner',
            'tag' => '#Curhat',
        ])->assertForbidden();

        $this->postJson("/api/menfess/{$postId}/comments", [
            'id' => 'comment_spoofed_create',
            'user_email' => $owner->email,
            'author_name' => 'Palsu',
            'text' => 'Komentar palsu',
        ])->assertForbidden();

        $this->postJson("/api/menfess/{$postId}/like", ['liker_email' => $owner->email])->assertForbidden();
        $this->postJson('/api/comments/comment_spoof_owner/like', ['liker_email' => $owner->email])->assertForbidden();
        $this->postJson('/api/users/follow', [
            'follower_email' => $owner->email,
            'target_email' => $attacker->email,
        ])->assertForbidden();
        $this->postJson('/api/users/greet', [
            'sender_email' => $owner->email,
            'recipient_email' => $attacker->email,
        ])->assertForbidden();
        $this->postJson('/api/users/profile', [
            'email' => $owner->email,
            'display_name' => 'Palsu',
            'handle' => '@palsu',
        ])->assertForbidden();
        $this->postJson("/api/menfess/{$postId}/repost", [
            'action' => 'repost',
            'privacy' => 'everyone',
            'user_email' => $owner->email,
        ])->assertForbidden();
        $this->patchJson("/api/menfess/{$postId}/repost", [
            'privacy' => 'everyone',
            'user_email' => $owner->email,
        ])->assertForbidden();

        $this->assertDatabaseMissing('menfess_posts', ['id' => 'post_spoofed_create']);
        $this->assertDatabaseMissing('menfess_comments', ['id' => 'comment_spoofed_create']);
        $this->assertDatabaseMissing('user_follows', ['follower_email' => $owner->email, 'following_email' => $attacker->email]);
        $this->assertSame('friends', MenfessRepost::where('post_id', $postId)->where('user_email', $owner->email)->firstOrFail()->privacy);
        $this->assertDatabaseMissing('menfess_reposts', ['post_id' => $postId, 'user_email' => $attacker->email]);

        // Server menghitung like sendiri dan mengabaikan jumlah dari klien.
        $this->withFirebaseToken('uid-spoof-owner', $owner->email);
        $this->postJson("/api/menfess/{$postId}/like", ['is_liked' => true, 'likes_count' => 500])
            ->assertOk()
            ->assertJsonPath('likes_count', 1)
            ->assertJsonPath('is_liked', true);
    }

    private function createTalkieUser(string $uid, string $email, array $extra = []): TalkieUser
    {
        return TalkieUser::create(array_merge([
            'firebase_uid' => $uid,
            'email' => $email,
            'display_name' => explode('@', $email)[0],
            'handle' => '@' . explode('.', explode('@', $email)[0])[0],
            'campus_short_name' => 'Unimal',
            'campus_full_name' => 'Universitas Malikussaleh',
            'angkatan' => '25',
            'nim_masked' => '250121***',
            'role_label' => "Mahasiswa Unimal '25",
            'status' => 'active',
            'last_seen_at' => now(),
        ], $extra));
    }

    private function createPostViaApi(TalkieUser $user, string $uid, string $id, bool $anonymous = true): string
    {
        $this->withFirebaseToken($uid, $user->email);
        $this->postJson('/api/menfess', [
            'id' => $id,
            'user_email' => $user->email,
            'author_name' => $anonymous ? 'Dikirim secara Anonim' : 'Pemilik Postingan',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'content' => 'Isi postingan ' . $id,
            'tag' => '#Curhat',
            'category' => 'Curhat',
            'is_anonymous' => $anonymous,
        ])->assertCreated();

        return $id;
    }

    private function makeFriends(TalkieUser $first, string $firstUid, TalkieUser $second, string $secondUid): void
    {
        $this->withFirebaseToken($firstUid, $first->email);
        $this->postJson('/api/users/follow', ['target_email' => $second->email])->assertOk();
        $this->withFirebaseToken($secondUid, $second->email);
        $this->postJson('/api/users/follow', ['target_email' => $first->email])
            ->assertOk()
            ->assertJsonPath('is_friend', true);
        $this->assertTrue(
            UserFollow::where('follower_email', $first->email)->where('following_email', $second->email)->exists()
            && UserFollow::where('follower_email', $second->email)->where('following_email', $first->email)->exists()
        );
    }

    private function assertRepostVisibility(
        string $postId,
        ?TalkieUser $viewer,
        ?string $viewerUid,
        int $expectedCount,
        bool $expectedReposted,
        ?string $expectedPrivacy,
        bool $expectInReposterProfile,
        string $reposterEmail = 'reposter.250121002@unimal.ac.id'
    ): void {
        if ($viewer !== null && $viewerUid !== null) {
            $this->withFirebaseToken($viewerUid, $viewer->email);
        } else {
            $this->flushHeaders();
            $this->withHeaders(['Authorization' => '']);
        }

        $feed = $this->getJson('/api/menfess')->assertOk();
        $post = $this->findPost($feed->json('data'), $postId);
        $this->assertNotNull($post, 'Postingan asli harus tetap ada di feed.');
        $this->assertSame($expectedCount, $post['repost_count']);
        $this->assertSame($expectedReposted, $post['is_reposted']);
        $this->assertSame($expectedPrivacy, $post['repost_privacy']);

        $detail = $this->getJson("/api/menfess/{$postId}")->assertOk()->json('data');
        $this->assertSame($expectedCount, $detail['repost_count']);
        $this->assertSame($expectedReposted, $detail['is_reposted']);

        $profile = $this->getJson('/api/users/detail?email=' . urlencode($reposterEmail))->assertOk();
        $reposted = $this->findPost($profile->json('reposted_posts'), $postId);
        if ($expectInReposterProfile) {
            $this->assertNotNull($reposted, 'Repost harus tampil di reposted_posts untuk viewer yang berhak.');
        } else {
            $this->assertNull($reposted, 'Repost privat tidak boleh bocor di reposted_posts.');
        }
    }

    private function findPost(array $posts, string $postId): ?array
    {
        foreach ($posts as $post) {
            if (($post['id'] ?? null) === $postId) {
                return $post;
            }
        }

        return null;
    }
}
