<?php

namespace Tests\Feature;

use App\Models\MenfessPost;
use App\Models\TalkieUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TalkieIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_initial_database_has_no_non_user_posts_or_messages(): void
    {
        $this->getJson('/api/menfess')
            ->assertOk()
            ->assertExactJson(['data' => []]);

        $this->getJson('/api/chats')->assertUnauthorized();
        $this->withFirebaseToken('firebase-empty-chat', 'empty.chat.250121099@unimal.ac.id');
        $this->getJson('/api/chats')->assertNotFound();
    }

    public function test_api_multi_user_menfess_and_chat_sync(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'ok']);

        $userA = 'andi.250121099@unimal.ac.id';
        $userB = 'budi.240121011@unimal.ac.id';

        $this->withFirebaseToken('firebase-andi-1', $userA);
        $this->postJson('/api/users/sync', [
            'email' => $userA,
            'campus_short_name' => 'Unimal',
            'campus_full_name' => 'Universitas Malikussaleh',
            'angkatan' => '25',
            'nim_masked' => '250121***',
            'role_label' => "Mahasiswa Unimal '25",
        ])->assertOk()->assertJson(['status' => 'synced']);

        $this->withFirebaseToken('firebase-budi-1', $userB);
        $this->postJson('/api/users/sync', [
            'email' => $userB,
            'campus_short_name' => 'Unimal',
            'campus_full_name' => 'Universitas Malikussaleh',
            'angkatan' => '24',
            'nim_masked' => '240121***',
            'role_label' => "Mahasiswa Unimal '24",
        ])->assertOk()->assertJson(['status' => 'synced']);

        $this->getJson('/api/users?exclude_email=' . urlencode($userA))
            ->assertOk()
            ->assertJsonFragment(['email' => $userB])
            ->assertJsonMissing(['email' => $userA]);

        // User A uploads a menfess
        $this->withFirebaseToken('firebase-andi-1', $userA);
        $this->postJson('/api/menfess', [
            'id' => 'menfess_user_a_1',
            'user_email' => $userA,
            'author_name' => 'Dikirim secara Anonim',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'content' => 'Halo semua dari Andi!',
            'tag' => '#Curhat',
            'category' => 'Curhat',
        ])->assertCreated();

        // User A sees it as own post; User B sees it as another user's post
        $this->getJson('/api/menfess?viewer_email=' . urlencode($userA))
            ->assertOk()
            ->assertJsonPath('data.0.id', 'menfess_user_a_1')
            ->assertJsonPath('data.0.is_user_post', true);

        $this->withFirebaseToken('firebase-budi-1', $userB);
        $this->getJson('/api/menfess?viewer_email=' . urlencode($userB))
            ->assertOk()
            ->assertJsonPath('data.0.id', 'menfess_user_a_1')
            ->assertJsonPath('data.0.is_user_post', false);

        // User B comments on User A's post
        $this->postJson('/api/menfess/menfess_user_a_1/comments', [
            'id' => 'c_user_b_1',
            'user_email' => $userB,
            'author_name' => 'budi',
            'text' => 'Komentar dari Budi!',
        ])->assertCreated();

        $this->withFirebaseToken('firebase-andi-1', $userA);
        $this->getJson('/api/menfess/menfess_user_a_1?viewer_email=' . urlencode($userA))
            ->assertOk()
            ->assertJsonPath('data.comments.0.id', 'c_user_b_1')
            ->assertJsonPath('data.comments.0.author_name', 'budi')
            ->assertJsonPath('data.comments.0.is_owner', false);

        // User A starts a direct chat room with User B
        $this->postJson('/api/chats', [
            'id' => 'chat_multi_1',
            'creator_email' => $userA,
            'recipient_email' => $userB,
            'sender_email' => $userA,
            'name' => 'Obrolan Kampus',
            'tag' => 'Curhat',
            'initial_message' => 'Halo dari User A!',
            'initial_message_id' => 'msg_user_a_1',
        ])->assertCreated();

        // User B sees User A's message with is_me = false
        $this->withFirebaseToken('firebase-budi-1', $userB);
        $this->getJson('/api/chats?viewer_email=' . urlencode($userB))
            ->assertOk()
            ->assertJsonPath('data.0.id', 'chat_multi_1')
            ->assertJsonPath('data.0.messages.0.is_me', false)
            ->assertJsonPath('data.0.messages.0.text', 'Halo dari User A!');

        // User B sends a reply
        $this->withFirebaseToken('firebase-budi-1', $userB);
        $this->postJson('/api/chats/chat_multi_1/messages', [
            'id' => 'msg_user_b_1',
            'sender_email' => $userB,
            'is_me' => true,
            'text' => 'Halo juga dari User B!',
            'type' => 'text',
        ])->assertCreated();

        // User A fetches single room: sees msg 1 as is_me=true, msg 2 as is_me=false
        $this->withFirebaseToken('firebase-andi-1', $userA);
        $this->getJson('/api/chats/chat_multi_1?viewer_email=' . urlencode($userA))
            ->assertOk()
            ->assertJsonPath('data.messages.0.is_me', true)
            ->assertJsonPath('data.messages.1.is_me', false)
            ->assertJsonPath('data.messages.1.text', 'Halo juga dari User B!');
    }

    public function test_admin_dashboard_pages_and_moderation(): void
    {
        $this->get('/admin')->assertRedirect('/login');

        $admin = User::where('email', 'admin@talkie.ac.id')->firstOrFail();

        $this->withFirebaseToken('firebase-contoh-1', 'contoh.250121021@unimal.ac.id');
        $this->postJson('/api/users/sync', [
            'email' => 'contoh.250121021@unimal.ac.id',
            'campus_short_name' => 'Unimal',
            'campus_full_name' => 'Universitas Malikussaleh',
            'angkatan' => '25',
            'nim_masked' => '250121***',
            'role_label' => "Mahasiswa Unimal '25",
        ])->assertOk();

        $this->postJson('/api/menfess', [
            'id' => 'menfess_admin_check_1',
            'user_email' => 'contoh.250121021@unimal.ac.id',
            'author_name' => 'Dikirim secara Anonim',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'content' => 'Postingan user nyata untuk moderasi admin',
            'tag' => '#Curhat',
            'category' => 'Curhat',
        ])->assertCreated();

        $this->postJson('/api/menfess/menfess_admin_check_1/comments', [
            'id' => 'c_admin_check_1',
            'user_email' => 'contoh.250121021@unimal.ac.id',
            'author_name' => 'contoh',
            'text' => 'Komentar user nyata',
        ])->assertCreated();

        $this->postJson('/api/chats', [
            'id' => 'chat_admin_check_1',
            'creator_email' => 'contoh.250121021@unimal.ac.id',
            'name' => 'Ruang User Nyata',
            'tag' => 'Curhat',
            'initial_message' => 'Pesan user nyata',
            'initial_message_id' => 'msg_admin_check_1',
        ])->assertCreated();

        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('Overview Database Talkie');
        $this->actingAs($admin)->get('/admin/users')->assertOk()->assertSee('contoh.250121021@unimal.ac.id');
        $this->actingAs($admin)->get('/admin/menfess')->assertOk()->assertSee('menfess_admin_check_1');
        $this->actingAs($admin)->get('/admin/menfess/menfess_admin_check_1')->assertOk()->assertSee('c_admin_check_1');
        $this->actingAs($admin)->get('/admin/chats')->assertNotFound();
        $this->actingAs($admin)->get('/admin/chats/chat_admin_check_1')->assertNotFound();

        $post = MenfessPost::findOrFail('menfess_admin_check_1');
        $this->actingAs($admin)->patch("/admin/menfess/{$post->id}/status", [
            'status' => 'flagged',
        ])->assertRedirect();

        $this->assertSame('flagged', $post->fresh()->status);

        $talkieUser = TalkieUser::firstOrFail();
        $this->actingAs($admin)->patch("/admin/users/{$talkieUser->id}/status", [
            'status' => 'suspended',
        ])->assertRedirect();

        $this->assertSame('suspended', $talkieUser->fresh()->status);

        // Admin edits user profile on Web Dashboard
        $this->actingAs($admin)
            ->get("/admin/users/{$talkieUser->id}/edit")
            ->assertOk()
            ->assertSee('Edit Akun Pengguna');

        $this->actingAs($admin)
            ->put("/admin/users/{$talkieUser->id}", [
                'email' => 'contoh.250121021@unimal.ac.id',
                'display_name' => 'Zaki Admin Edited',
                'handle' => 'zaki_admin',
                'bio' => 'Bio diubah oleh Admin',
                'campus_short_name' => 'Unimal',
                'campus_full_name' => 'Universitas Malikussaleh',
                'angkatan' => '25',
                'nim_masked' => '250121***',
                'status' => 'active',
            ])
            ->assertRedirect(route('admin.users.index'));

        $talkieUser->refresh();
        $this->assertSame('Zaki Admin Edited', $talkieUser->display_name);
        $this->assertSame('@zaki_admin', $talkieUser->handle);
        $this->assertSame('Bio diubah oleh Admin', $talkieUser->bio);
    }

    public function test_api_user_profile_update_and_avatar_upload(): void
    {
        $email = 'zaki.250180163@mhs.unimal.ac.id';

        $this->withFirebaseToken('firebase-zaki-1', $email);
        $this->postJson('/api/users/sync', [
            'email' => $email,
            'campus_short_name' => 'Unimal',
            'campus_full_name' => 'Universitas Malikussaleh',
            'angkatan' => '25',
            'nim_masked' => '250180***',
            'role_label' => "Mahasiswa Unimal '25",
        ])->assertOk();

        // Update profile name, handle, bio
        $this->postJson('/api/users/profile', [
            'email' => $email,
            'display_name' => 'Zaki Ardan',
            'handle' => 'zaki_unimal',
            'bio' => 'Mahasiswa Informatika Unimal',
        ])->assertOk()
            ->assertJsonPath('status', 'updated')
            ->assertJsonPath('user.display_name', 'Zaki Ardan')
            ->assertJsonPath('user.handle', '@zaki_unimal')
            ->assertJsonPath('user.bio', 'Mahasiswa Informatika Unimal');

        // Re-syncing on login should preserve custom profile fields
        $this->postJson('/api/users/sync', [
            'email' => $email,
            'display_name' => 'DefaultName',
            'handle' => '@default',
        ])->assertOk()
            ->assertJsonPath('user.display_name', 'Zaki Ardan')
            ->assertJsonPath('user.handle', '@zaki_unimal');

        // Upload avatar via base64 (1x1 PNG)
        $tinyPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $avatarRes = $this->postJson('/api/users/avatar', [
            'email' => $email,
            'avatar_base64' => $tinyPngBase64,
            'extension' => 'png',
        ])->assertOk()
            ->assertJsonPath('status', 'ok');

        $avatarUrl = $avatarRes->json('avatar_url');
        $this->assertNotEmpty($avatarUrl);
        $this->assertStringStartsWith('/api/avatars/', $avatarUrl);
        $savedPath = storage_path('app/avatars/' . basename($avatarUrl));
        $this->assertFileExists($savedPath);

        $avatarResponse = $this->get($avatarUrl)->assertOk();
        $this->assertStringStartsWith('image/png', (string) $avatarResponse->headers->get('Content-Type'));
        $this->assertSame('nosniff', $avatarResponse->headers->get('X-Content-Type-Options'));

        $this->getJson('/api/users/profile?email=' . urlencode($email))
            ->assertOk()
            ->assertJsonPath('user.display_name', 'Zaki Ardan')
            ->assertJsonPath('user.avatar_url', $avatarUrl);

        @unlink($savedPath);
    }

    public function test_api_tiktok_style_follow_friend_profile_and_greet(): void
    {
        $userA = 'zaki.250180163@mhs.unimal.ac.id';
        $userB = 'nadia.240631019@ui.ac.id';

        $this->withFirebaseToken('firebase-zaki-2', $userA);
        $this->postJson('/api/users/sync', [
            'email' => $userA,
            'display_name' => 'Zaki',
            'handle' => '@zaki',
            'campus_short_name' => 'Unimal',
        ])->assertOk();

        $this->withFirebaseToken('firebase-nadia-2', $userB);
        $this->postJson('/api/users/sync', [
            'email' => $userB,
            'display_name' => 'Nadia',
            'handle' => '@nadia',
            'campus_short_name' => 'UI',
        ])->assertOk();

        // User B uploads an avatar and creates a public menfess
        $tinyPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $avatarRes = $this->postJson('/api/users/avatar', [
            'email' => $userB,
            'avatar_base64' => $tinyPngBase64,
            'extension' => 'png',
        ])->assertOk();
        $avatarUrlB = $avatarRes->json('avatar_url');

        $this->postJson('/api/menfess', [
            'id' => 'menfess_public_b',
            'user_email' => $userB,
            'author_name' => 'Dikirim publik (@nadia)',
            'author_handle' => 'Baru saja • [Base Talkie]',
            'content' => 'Postingan publik dari Nadia!',
            'tag' => '#Kampus',
            'is_anonymous' => false,
        ])->assertCreated();

        // User A sees Nadia's avatar on her public post
        $this->getJson('/api/menfess?viewer_email=' . urlencode($userA))
            ->assertOk()
            ->assertJsonPath('data.0.author_avatar_url', $avatarUrlB);

        // User A follows User B -> following
        $this->withFirebaseToken('firebase-zaki-2', $userA);
        $this->postJson('/api/users/follow', [
            'follower_email' => $userA,
            'target_email' => $userB,
        ])->assertOk()
            ->assertJsonPath('is_following', true)
            ->assertJsonPath('is_friend', false)
            ->assertJsonPath('follow_status', 'following');

        // User B sees follow_status = 'follow_back' when inspecting User A
        $this->withFirebaseToken('firebase-nadia-2', $userB);
        $this->getJson('/api/users/detail?email=' . urlencode($userA) . '&viewer_email=' . urlencode($userB))
            ->assertOk()
            ->assertJsonPath('user.follow_status', 'follow_back')
            ->assertJsonPath('user.followers_count', 0)
            ->assertJsonPath('user.following_count', 1);

        // User B follows User A back -> mutual friends ('friends')
        $this->postJson('/api/users/follow', [
            'follower_email' => $userB,
            'target_email' => $userA,
        ])->assertOk()
            ->assertJsonPath('is_following', true)
            ->assertJsonPath('is_follower', true)
            ->assertJsonPath('is_friend', true)
            ->assertJsonPath('follow_status', 'friends');

        // User A greets User B via /api/users/greet (TikTok-style wave)
        $this->withFirebaseToken('firebase-zaki-2', $userA);
        $greetRes = $this->postJson('/api/users/greet', [
            'sender_email' => $userA,
            'recipient_email' => $userB,
            'message' => '👋 Hai Nadia! Salam kenal!',
        ])->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.peer_email', $userB)
            ->assertJsonPath('data.avatar_url', $avatarUrlB)
            ->assertJsonPath('data.is_teman', true)
            ->assertJsonPath('data.messages.0.text', '👋 Hai Nadia! Salam kenal!');

        $roomId = $greetRes->json('data.id');
        $this->assertNotEmpty($roomId);

        // User B sees the greeting in /api/chats
        $this->withFirebaseToken('firebase-nadia-2', $userB);
        $this->getJson('/api/chats?viewer_email=' . urlencode($userB))
            ->assertOk()
            ->assertJsonPath('data.0.id', $roomId)
            ->assertJsonPath('data.0.messages.0.is_me', false)
            ->assertJsonPath('data.0.messages.0.text', '👋 Hai Nadia! Salam kenal!');

        // Starting a "new chat" with Nadia (even by display name only) reuses the same room & preserves old messages
        $this->withFirebaseToken('firebase-zaki-2', $userA);
        $reusedRes = $this->postJson('/api/chats', [
            'id' => 'chat_duplicate_attempt',
            'creator_email' => $userA,
            'name' => 'Nadia',
            'tag' => 'Teman',
            'initial_message' => 'Pesan lanjutan lewat Pesan Baru',
            'initial_message_id' => 'msg_followup_1',
        ])->assertOk()
            ->assertJsonPath('status', 'reused')
            ->assertJsonPath('id', $roomId);

        $this->assertCount(2, $reusedRes->json('data.messages'));
        $this->assertSame('👋 Hai Nadia! Salam kenal!', $reusedRes->json('data.messages.0.text'));
        $this->assertSame('Pesan lanjutan lewat Pesan Baru', $reusedRes->json('data.messages.1.text'));

        @unlink(storage_path('app/avatars/' . basename($avatarUrlB)));
    }

    public function test_store_chat_does_not_reuse_room_with_different_peer_on_name_collision(): void
    {
        $userA = 'andi.250121099@unimal.ac.id';
        $userB = 'budi.240121011@unimal.ac.id';
        $userC = 'citra.250121022@unimal.ac.id';

        foreach ([[$userA, 'Andi', '@andi'], [$userB, 'Nadia', '@nadia_b'], [$userC, 'Nadia', '@nadia_c']] as [$email, $name, $handle]) {
            $this->withFirebaseToken('firebase-collision-' . md5($email), $email);
            $this->postJson('/api/users/sync', [
                'display_name' => $name,
                'handle' => $handle,
            ])->assertOk();
        }

        $this->withFirebaseToken('firebase-collision-' . md5($userA), $userA);
        $greet = $this->postJson('/api/users/greet', [
            'recipient_email' => $userB,
            'message' => 'Halo Nadia B',
        ])->assertOk();
        $roomWithB = $greet->json('data.id');

        $newChat = $this->postJson('/api/chats', [
            'id' => 'chat_collision_nadia_c',
            'recipient_email' => $userC,
            'name' => 'Nadia',
            'initial_message' => 'Halo Nadia C',
            'initial_message_id' => 'msg_collision_nadia_c',
        ])->assertCreated()
            ->assertJsonPath('status', 'created')
            ->assertJsonPath('data.peer_email', $userC);

        $this->assertNotSame($roomWithB, $newChat->json('id'));
        $this->getJson('/api/chats')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_api_social_notifications_and_fcm_token(): void
    {
        $userA = 'zaki.250180163@mhs.unimal.ac.id';
        $userB = 'nadia.240631019@ui.ac.id';
        $uidA = 'firebase-zaki-notif';
        $uidB = 'firebase-nadia-notif';

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/users/sync', [
            'email' => $userA,
            'display_name' => 'Zaki',
            'handle' => '@zaki',
        ])->assertOk();

        $this->withFirebaseToken($uidB, $userB);
        $this->postJson('/api/users/sync', [
            'email' => $userB,
            'display_name' => 'Nadia',
            'handle' => '@nadia',
        ])->assertOk();

        // Register FCM token for User A (identity comes from Bearer token)
        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/users/fcm-token', [
            'fcm_token' => 'fake_fcm_device_token_abc',
            'platform' => 'android',
        ])->assertOk()->assertJsonPath('status', 'ok');

        // 1. Follow & Follow Back notifications
        $this->withFirebaseToken($uidB, $userB);
        $this->postJson('/api/users/follow', [
            'follower_email' => $userB,
            'target_email' => $userA,
        ])->assertOk();

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/users/follow', [
            'follower_email' => $userA,
            'target_email' => $userB,
        ])->assertOk();

        // User B receives follow_back notification; User A receives follow notification
        $this->withFirebaseToken($uidA, $userA);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['type' => 'follow', 'actor_email' => $userB]);

        $this->withFirebaseToken($uidB, $userB);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['type' => 'follow_back', 'actor_email' => $userA]);

        // 2. Friend posts a new public menfess -> mutual friend receives friend_post notification
        $this->postJson('/api/menfess', [
            'id' => 'menfess_friend_notif_1',
            'user_email' => $userB,
            'author_name' => 'Dikirim publik (@nadia)',
            'author_handle' => 'Baru saja • [Base Talkie]',
            'content' => 'Postingan baru untuk notifikasi teman!',
            'tag' => '#Info',
            'is_anonymous' => false,
        ])->assertCreated();

        $this->withFirebaseToken($uidA, $userA);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['type' => 'friend_post', 'related_post_id' => 'menfess_friend_notif_1']);

        // 3. Like & Comment notifications
        $this->postJson('/api/menfess/menfess_friend_notif_1/like', [
            'is_liked' => true,
            'likes_count' => 1,
            'liker_email' => $userA,
        ])->assertOk();

        $this->postJson('/api/menfess/menfess_friend_notif_1/comments', [
            'id' => 'c_notif_1',
            'user_email' => $userA,
            'author_name' => 'Zaki',
            'text' => 'Mantap banget!',
        ])->assertCreated();

        $this->withFirebaseToken($uidB, $userB);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['type' => 'like', 'actor_email' => $userA])
            ->assertJsonFragment(['type' => 'comment', 'actor_email' => $userA]);

        // 4. Incoming message notification
        $this->withFirebaseToken($uidB, $userB);
        $this->postJson('/api/users/greet', [
            'sender_email' => $userB,
            'recipient_email' => $userA,
            'message' => 'Hai Zaki, ada info tugas!',
        ])->assertOk();

        $this->withFirebaseToken($uidA, $userA);
        $notifResA = $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['type' => 'message', 'actor_email' => $userB]);

        $firstNotifId = $notifResA->json('data.0.id');
        $this->postJson("/api/notifications/{$firstNotifId}/read")->assertOk();
        $this->postJson('/api/notifications/read-all')->assertOk();

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
    }

    public function test_public_post_author_label_uses_display_name_and_username(): void
    {
        $email = 'jekjekk.label@unimal.ac.id';
        $uid = 'firebase-author-label';

        $this->withFirebaseToken($uid, $email);
        $this->postJson('/api/users/sync', [
            'email' => $email,
            'display_name' => 'zaki',
            'handle' => '@jekjekk',
        ])->assertOk();

        $legacy = MenfessPost::create([
            'id' => 'menfess_author_label_legacy',
            'user_email' => $email,
            'author_name' => 'Dikirim publik (@jekjekk)',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'time_ago' => 'Baru saja',
            'content' => 'Postingan lama',
            'tag' => '#Random',
            'category' => 'Curhat',
            'base_type' => 'Base Talkie (-Ikie!)',
            'is_anonymous' => false,
            'allow_comments' => true,
            'is_user_post' => true,
            'status' => 'published',
        ]);

        $this->flushHeaders();
        $this->withHeaders(['Authorization' => '']);
        $feed = $this->getJson('/api/menfess')->assertOk();
        $legacyItem = collect($feed->json('data'))->firstWhere('id', $legacy->id);
        $this->assertNotNull($legacyItem);
        $this->assertSame('zaki (@jekjekk)', $legacyItem['author_name']);

        $this->getJson('/api/menfess/' . $legacy->id)
            ->assertOk()
            ->assertJsonPath('data.author_name', 'zaki (@jekjekk)');

        $this->getJson('/api/users/detail?email=' . urlencode($email))
            ->assertOk()
            ->assertJsonPath('posts.0.author_name', 'zaki (@jekjekk)');

        $this->withFirebaseToken($uid, $email);
        $this->postJson('/api/menfess', [
            'id' => 'menfess_author_label_public',
            'user_email' => $email,
            'author_name' => 'Dikirim publik (@palsu)',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'content' => 'Postingan publik baru',
            'tag' => '#Random',
            'is_anonymous' => false,
        ])->assertCreated()
            ->assertJsonPath('data.author_name', 'zaki (@jekjekk)');
        $this->assertDatabaseHas('menfess_posts', [
            'id' => 'menfess_author_label_public',
            'author_name' => 'zaki (@jekjekk)',
        ]);

        $this->postJson('/api/menfess', [
            'id' => 'menfess_author_label_anonymous',
            'user_email' => $email,
            'author_name' => 'Dikirim secara Anonim',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'content' => 'Postingan anonim',
            'tag' => '#Random',
            'is_anonymous' => true,
        ])->assertCreated()
            ->assertJsonPath('data.author_name', 'Dikirim secara Anonim');

        $this->postJson('/api/users/profile', [
            'display_name' => 'Zaki Baru',
            'handle' => 'jekjekk_baru',
        ])->assertOk();

        $updatedFeed = $this->getJson('/api/menfess')->assertOk();
        $updatedLegacy = collect($updatedFeed->json('data'))->firstWhere('id', $legacy->id);
        $this->assertNotNull($updatedLegacy);
        $this->assertSame('Zaki Baru (@jekjekk_baru)', $updatedLegacy['author_name']);
    }

    public function test_chat_message_ticks_follow_sent_delivered_read_lifecycle(): void
    {
        $userA = 'tick.a.250121001@unimal.ac.id';
        $userB = 'tick.b.250121002@unimal.ac.id';
        $uidA = 'firebase-tick-a';
        $uidB = 'firebase-tick-b';

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/users/sync', ['email' => $userA])->assertOk();
        $this->withFirebaseToken($uidB, $userB);
        $this->postJson('/api/users/sync', ['email' => $userB])->assertOk();

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/chats', [
            'id' => 'chat_ticks_1',
            'recipient_email' => $userB,
            'name' => 'Teman Tik',
            'initial_message' => 'Cek centang',
            'initial_message_id' => 'msg_tick_1',
        ])->assertCreated();

        $this->getJson('/api/chats/chat_ticks_1')
            ->assertOk()
            ->assertJsonPath('data.messages.0.delivery_status', 'sent');

        $this->withFirebaseToken($uidB, $userB);
        $this->getJson('/api/chats?viewer_email=' . urlencode($userB))
            ->assertOk()
            ->assertJsonPath('data.0.messages.0.is_me', false);

        $this->withFirebaseToken($uidA, $userA);
        $this->getJson('/api/chats/chat_ticks_1')
            ->assertOk()
            ->assertJsonPath('data.messages.0.delivery_status', 'delivered');

        $this->withFirebaseToken($uidB, $userB);
        $this->getJson('/api/chats?viewer_email=' . urlencode($userB))
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('data.0.messages.0.is_me', false);
        $this->postJson('/api/chats/chat_ticks_1/read')->assertOk();
        $this->getJson('/api/chats?viewer_email=' . urlencode($userB))
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 0);
        $this->getJson('/api/chats/chat_ticks_1')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $this->withFirebaseToken($uidA, $userA);
        $this->getJson('/api/chats/chat_ticks_1')
            ->assertOk()
            ->assertJsonPath('data.messages.0.delivery_status', 'read');
        $this->assertDatabaseHas('chat_messages', [
            'id' => 'msg_tick_1',
            'chat_room_id' => 'chat_ticks_1',
        ]);
        $message = \App\Models\ChatMessage::findOrFail('msg_tick_1');
        $this->assertNotNull($message->delivered_at);
        $this->assertNotNull($message->read_at);
    }

    public function test_chat_room_returns_latest_messages_in_ascending_order(): void
    {
        $userA = 'latest.a.250121001@unimal.ac.id';
        $userB = 'latest.b.250121002@unimal.ac.id';
        $uidA = 'firebase-latest-a';
        $uidB = 'firebase-latest-b';

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/users/sync', ['email' => $userA])->assertOk();
        $this->withFirebaseToken($uidB, $userB);
        $this->postJson('/api/users/sync', ['email' => $userB])->assertOk();

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/chats', [
            'id' => 'chat_latest_1',
            'recipient_email' => $userB,
            'name' => 'Teman Terbaru',
            'initial_message' => 'Pesan pertama',
            'initial_message_id' => 'msg_latest_1',
        ])->assertCreated();

        $this->withFirebaseToken($uidB, $userB);
        $this->postJson('/api/chats/chat_latest_1/messages', [
            'id' => 'msg_latest_2',
            'text' => 'Pesan kedua',
            'type' => 'text',
        ])->assertCreated();
        $this->postJson('/api/chats/chat_latest_1/messages', [
            'id' => 'msg_latest_3',
            'text' => '{"question":"Pulang naik apa?","options":["Bus","Kereta"]}',
            'type' => 'poll',
            'last_message' => '📊 Poll: Pulang naik apa?',
        ])->assertCreated();

        $this->withFirebaseToken($uidA, $userA);
        $this->getJson('/api/chats/chat_latest_1')
            ->assertOk()
            ->assertJsonPath('data.messages.0.id', 'msg_latest_1')
            ->assertJsonPath('data.messages.1.id', 'msg_latest_2')
            ->assertJsonPath('data.messages.2.id', 'msg_latest_3')
            ->assertJsonPath('data.messages.2.type', 'poll')
            ->assertJsonPath('data.unread_count', 2);
    }

    public function test_chat_poll_votes_are_persisted_and_visible_to_both_participants(): void
    {
        $this->postJson('/api/chats/chat_poll_1/messages/msg_poll_1/poll-vote', [
            'option_index' => 1,
        ])->assertUnauthorized();

        $userA = 'poll.a.250121001@unimal.ac.id';
        $userB = 'poll.b.250121002@unimal.ac.id';
        $userC = 'poll.c.250121003@unimal.ac.id';
        $uidA = 'firebase-poll-a';
        $uidB = 'firebase-poll-b';
        $uidC = 'firebase-poll-c';

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/users/sync', ['email' => $userA])->assertOk();
        $this->withFirebaseToken($uidB, $userB);
        $this->postJson('/api/users/sync', ['email' => $userB])->assertOk();
        $this->withFirebaseToken($uidC, $userC);
        $this->postJson('/api/users/sync', ['email' => $userC])->assertOk();

        $this->withFirebaseToken($uidA, $userA);
        $this->postJson('/api/chats', [
            'id' => 'chat_poll_1',
            'recipient_email' => $userB,
            'name' => 'Teman Poll',
            'initial_message' => 'Halo poll',
            'initial_message_id' => 'msg_poll_0',
        ])->assertCreated();
        $this->postJson('/api/chats/chat_poll_1/messages', [
            'id' => 'msg_poll_1',
            'text' => json_encode([
                'question' => 'Pulang naik apa?',
                'options' => ['Bus', 'Kereta', 'Pesawat'],
            ]),
            'type' => 'poll',
            'last_message' => '📊 Poll: Pulang naik apa?',
        ])->assertCreated();

        $this->withFirebaseToken($uidB, $userB);
        $voteResponse = $this->postJson('/api/chats/chat_poll_1/messages/msg_poll_1/poll-vote', [
            'option_index' => 1,
        ])->assertOk()
            ->assertJsonPath('data.poll_my_vote', 1);
        $this->assertSame(1, $voteResponse->json('data.poll_votes.1'));

        $bView = $this->getJson('/api/chats/chat_poll_1')->assertOk();
        $this->assertSame(1, $bView->json('data.messages.1.poll_my_vote'));
        $this->assertSame(1, $bView->json('data.messages.1.poll_votes.1'));

        $this->withFirebaseToken($uidA, $userA);
        $aView = $this->getJson('/api/chats/chat_poll_1')->assertOk();
        $this->assertNull($aView->json('data.messages.1.poll_my_vote'));
        $this->assertSame(1, $aView->json('data.messages.1.poll_votes.1'));

        $this->postJson('/api/chats/chat_poll_1/messages/msg_poll_1/poll-vote', [
            'option_index' => 0,
        ])->assertOk()->assertJsonPath('data.poll_my_vote', 0);

        $this->withFirebaseToken($uidB, $userB);
        $changedVote = $this->postJson('/api/chats/chat_poll_1/messages/msg_poll_1/poll-vote', [
            'option_index' => 0,
        ])->assertOk()
            ->assertJsonPath('data.poll_my_vote', 0);
        $this->assertSame(2, $changedVote->json('data.poll_votes.0'));
        $this->assertNull($changedVote->json('data.poll_votes.1'));
        $this->assertDatabaseCount('chat_poll_votes', 2);

        $this->postJson('/api/chats/chat_poll_1/messages/msg_poll_1/poll-vote', [
            'option_index' => 9,
        ])->assertUnprocessable();

        $this->withFirebaseToken($uidC, $userC);
        $this->postJson('/api/chats/chat_poll_1/messages/msg_poll_1/poll-vote', [
            'option_index' => 0,
        ])->assertNotFound();
    }

    public function test_menfess_video_upload_requires_auth_and_valid_file(): void
    {
        $this->postJson('/api/menfess/video')->assertUnauthorized();

        $email = 'video.menfess.250121004@unimal.ac.id';
        $this->withFirebaseToken('firebase-menfess-video', $email);
        $this->postJson('/api/users/sync', ['email' => $email])->assertOk();

        $this->postJson('/api/menfess/video', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');

        $badFile = \Illuminate\Http\UploadedFile::fake()->create('payload.exe', 10, 'application/octet-stream');
        $this->post('/api/menfess/video', ['video' => $badFile], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Format video harus MP4, MOV, WEBM, MKV, AVI, M4V, atau 3GP.');
    }

    public function test_chat_media_upload_requires_auth_and_valid_file(): void
    {
        $this->postJson('/api/chats/media')->assertUnauthorized();

        $email = 'media.chat.250121003@unimal.ac.id';
        $this->withFirebaseToken('firebase-chat-media', $email);
        $this->postJson('/api/users/sync', ['email' => $email])->assertOk();

        $this->postJson('/api/chats/media', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $badFile = \Illuminate\Http\UploadedFile::fake()->create('payload.exe', 10, 'application/octet-stream');
        $this->post('/api/chats/media', ['file' => $badFile], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Format file tidak didukung.');
    }
}
