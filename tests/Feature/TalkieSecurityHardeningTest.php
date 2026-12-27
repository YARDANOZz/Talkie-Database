<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\MenfessComment;
use App\Models\MenfessCommentLike;
use App\Models\MenfessPost;
use App\Models\MenfessPostLike;
use App\Models\MenfessPostSave;
use App\Models\MenfessRepost;
use App\Models\TalkieUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class TalkieSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private const JPEG_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCdABmX/9k=';

    private const WEBP_BASE64 = 'UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/vuUAAA=';

    public function test_chat_endpoints_require_token_and_enforce_membership_and_sender_identity(): void
    {
        $userA = $this->createTalkieUser('uid-chat-a', 'chat.a.250121001@unimal.ac.id');
        $userB = $this->createTalkieUser('uid-chat-b', 'chat.b.250121002@unimal.ac.id');
        $userC = $this->createTalkieUser('uid-chat-c', 'chat.c.250121003@unimal.ac.id');

        $room = ChatRoom::create([
            'id' => 'chat_private_ab',
            'creator_email' => $userA->email,
            'recipient_email' => $userB->email,
            'name' => 'Budi',
            'tag' => 'Teman',
            'avatar_text' => 'BU',
            'status' => 'Aktif',
            'last_message' => 'Halo',
            'last_time' => '10:00',
        ]);

        // Tanpa token dan token invalid wajib ditolak.
        $this->getJson('/api/chats')->assertUnauthorized();
        $this->getJson('/api/chats/' . $room->id)->assertUnauthorized();
        $this->postJson('/api/chats', ['name' => 'X', 'initial_message' => 'Hi'])->assertUnauthorized();
        $this->postJson('/api/chats/' . $room->id . '/messages', ['text' => 'Hi'])->assertUnauthorized();
        $this->postJson('/api/chats/' . $room->id . '/read')->assertUnauthorized();

        $this->withToken('invalid.token.value')->getJson('/api/chats')->assertUnauthorized();
        $this->withToken('invalid.token.value')->postJson('/api/chats/' . $room->id . '/messages', ['text' => 'Hi'])->assertUnauthorized();

        // Anggota sah dapat membaca; non-anggota ditolak.
        $this->withFirebaseToken('uid-chat-a', $userA->email);
        $this->getJson('/api/chats?viewer_email=' . urlencode($userB->email))
            ->assertOk()
            ->assertJsonPath('data.0.id', $room->id)
            ->assertJsonPath('data.0.peer_email', $userB->email);

        $this->withFirebaseToken('uid-chat-c', $userC->email);
        $this->getJson('/api/chats')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/chats/' . $room->id)->assertNotFound();
        $this->postJson('/api/chats/' . $room->id . '/messages', ['text' => 'Menyusup'])->assertNotFound();
        $this->postJson('/api/chats/' . $room->id . '/read')->assertNotFound();

        // Pengguna A tidak bisa mengirim pesan atas nama B atau membuat chat atas nama B.
        $this->withFirebaseToken('uid-chat-a', $userA->email);
        $this->postJson('/api/chats/' . $room->id . '/messages', [
            'id' => 'msg_spoof_sender',
            'sender_email' => $userB->email,
            'text' => 'Palsu',
        ])->assertForbidden();
        $this->assertDatabaseMissing('chat_messages', ['id' => 'msg_spoof_sender']);

        $this->postJson('/api/chats', [
            'id' => 'chat_spoof_creator',
            'creator_email' => $userB->email,
            'recipient_email' => $userA->email,
            'name' => 'Palsu',
            'initial_message' => 'Palsu',
        ])->assertForbidden();
        $this->assertDatabaseMissing('chat_rooms', ['id' => 'chat_spoof_creator']);

        // Pengguna A mengirim pesan sah: identitas diambil dari token.
        $this->postJson('/api/chats/' . $room->id . '/messages', [
            'id' => 'msg_valid_a',
            'text' => 'Halo dari A',
            'type' => 'text',
        ])->assertCreated();
        $this->assertDatabaseHas('chat_messages', [
            'id' => 'msg_valid_a',
            'chat_room_id' => $room->id,
            'sender_email' => $userA->email,
        ]);

        // Pengguna B (anggota) dapat membalas; FCM/notifikasi hanya untuk penerima yang benar.
        $this->withFirebaseToken('uid-chat-b', $userB->email);
        $this->postJson('/api/chats/' . $room->id . '/messages', [
            'id' => 'msg_valid_b',
            'text' => 'Halo dari B',
            'type' => 'text',
        ])->assertCreated();
        $this->getJson('/api/chats/' . $room->id)
            ->assertOk()
            ->assertJsonPath('data.messages.0.is_me', false)
            ->assertJsonPath('data.messages.1.is_me', true)
            ->assertJsonPath('data.messages.1.sender_email', $userB->email);

        $this->withFirebaseToken('uid-chat-a', $userA->email);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['type' => 'message', 'actor_email' => $userB->email, 'related_chat_id' => $room->id]);

        $this->withFirebaseToken('uid-chat-c', $userC->email);
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unread_count', 0);

        // Mark as read hanya untuk anggota.
        $this->withFirebaseToken('uid-chat-b', $userB->email);
        $this->postJson('/api/chats/' . $room->id . '/read')->assertOk();
        $this->assertSame(0, (int) $room->fresh()->unread_count);

        // Menandai room orang lain sebagai dibaca ditolak dan tidak mengubah counter.
        $room->update(['unread_count' => 3]);
        $this->withFirebaseToken('uid-chat-c', $userC->email);
        $this->postJson('/api/chats/' . $room->id . '/read')->assertNotFound();
        $this->assertSame(3, (int) $room->fresh()->unread_count);
    }

    public function test_legacy_room_with_all_is_me_true_displays_correct_peer_and_message_sides(): void
    {
        $moza = $this->createTalkieUser('uid-legacy-moza', 'moza.250121001@unimal.ac.id');
        $moza->update(['display_name' => 'moza', 'handle' => '@moza']);

        $zaki = $this->createTalkieUser('uid-legacy-zaki', 'zaki.250121002@unimal.ac.id');
        $zaki->update(['display_name' => 'zaki', 'handle' => '@zaki']);

        $room = ChatRoom::create([
            'id' => 'chat_legacy_zaki_moza',
            'creator_email' => $moza->email,
            'recipient_email' => $zaki->email,
            'name' => 'zaki',
            'tag' => 'Unimal',
            'avatar_text' => 'ZA',
            'status' => "Mahasiswa Unimal '25",
            'is_anonim' => false,
            'is_teman' => false,
            'last_message' => 'bntar yaa',
            'last_time' => '13:23',
        ]);

        $base = now()->subMinutes(5);
        ChatMessage::create([
            'id' => 'msg_legacy_moza_1',
            'chat_room_id' => $room->id,
            'sender_email' => $moza->email,
            'is_me' => true,
            'text' => 'ini chatnya gabisa langsung ke chat terbaru gtu, masa mesti scroll ke bawah dlu',
            'time' => '12:44',
            'type' => 'text',
        ])->forceFill(['created_at' => $base])->save();

        ChatMessage::create([
            'id' => 'msg_legacy_zaki_1',
            'chat_room_id' => $room->id,
            'sender_email' => $zaki->email,
            'is_me' => true,
            'text' => 'bntar yaa',
            'time' => '13:16',
            'type' => 'text',
        ])->forceFill(['created_at' => $base->copy()->addMinute()])->save();

        ChatMessage::create([
            'id' => 'msg_legacy_moza_2',
            'chat_room_id' => $room->id,
            'sender_email' => $moza->email,
            'is_me' => true,
            'text' => 'kok blm brubah ya',
            'time' => '13:21',
            'type' => 'text',
        ])->forceFill(['created_at' => $base->copy()->addMinutes(2)])->save();

        $this->withFirebaseToken('uid-legacy-zaki', $zaki->email);
        $this->getJson('/api/chats')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $room->id)
            ->assertJsonPath('data.0.peer_email', $moza->email)
            ->assertJsonPath('data.0.name', 'moza')
            ->assertJsonPath('data.0.messages.0.sender_email', $moza->email)
            ->assertJsonPath('data.0.messages.0.is_me', false)
            ->assertJsonPath('data.0.messages.1.sender_email', $zaki->email)
            ->assertJsonPath('data.0.messages.1.is_me', true)
            ->assertJsonPath('data.0.messages.2.sender_email', $moza->email)
            ->assertJsonPath('data.0.messages.2.is_me', false);

        $this->getJson('/api/chats/' . $room->id)
            ->assertOk()
            ->assertJsonPath('data.peer_email', $moza->email)
            ->assertJsonPath('data.name', 'moza')
            ->assertJsonPath('data.messages.0.is_me', false)
            ->assertJsonPath('data.messages.1.is_me', true)
            ->assertJsonPath('data.messages.2.is_me', false);

        $this->withFirebaseToken('uid-legacy-moza', $moza->email);
        $this->getJson('/api/chats')
            ->assertOk()
            ->assertJsonPath('data.0.peer_email', $zaki->email)
            ->assertJsonPath('data.0.name', 'zaki')
            ->assertJsonPath('data.0.messages.0.is_me', true)
            ->assertJsonPath('data.0.messages.1.is_me', false)
            ->assertJsonPath('data.0.messages.2.is_me', true);
    }

    public function test_avatar_upload_validates_real_content_size_and_serves_safe_headers(): void
    {
        $user = $this->createTalkieUser('uid-avatar-user', 'avatar.user.250121001@unimal.ac.id');
        $this->withFirebaseToken('uid-avatar-user', $user->email);

        $uploadedFiles = [];
        try {
            // PNG valid via base64.
            $pngRes = $this->postJson('/api/users/avatar', [
                'email' => $user->email,
                'avatar_base64' => 'data:image/png;base64,' . self::PNG_BASE64,
                'extension' => 'php',
            ])->assertOk()->assertJsonPath('status', 'ok');
            $pngUrl = $pngRes->json('avatar_url');
            $this->assertStringStartsWith('/api/avatars/avatar_' . $user->id . '_', $pngUrl);
            $this->assertStringEndsWith('.png', $pngUrl);
            $pngPath = storage_path('app/avatars/' . basename($pngUrl));
            $uploadedFiles[] = $pngPath;
            $this->assertFileExists($pngPath);

            $serveRes = $this->get($pngUrl)->assertOk();
            $this->assertSame('image/png', $serveRes->headers->get('Content-Type'));
            $this->assertSame('nosniff', $serveRes->headers->get('X-Content-Type-Options'));

            // JPEG valid via multipart.
            $jpegFile = UploadedFile::fake()->createWithContent('avatar.jpg', base64_decode(self::JPEG_BASE64));
            $jpegRes = $this->post('/api/users/avatar', [
                'email' => $user->email,
                'avatar' => $jpegFile,
            ], ['Accept' => 'application/json'])->assertOk();
            $jpegUrl = $jpegRes->json('avatar_url');
            $this->assertStringEndsWith('.jpg', $jpegUrl);
            $jpegPath = storage_path('app/avatars/' . basename($jpegUrl));
            $uploadedFiles[] = $jpegPath;
            $this->assertFileExists($jpegPath);
            $this->assertSame('image/jpeg', $this->get($jpegUrl)->headers->get('Content-Type'));

            // WebP valid via multipart.
            $webpFile = UploadedFile::fake()->createWithContent('avatar.webp', base64_decode(self::WEBP_BASE64));
            $webpRes = $this->post('/api/users/avatar', [
                'email' => $user->email,
                'avatar' => $webpFile,
            ], ['Accept' => 'application/json'])->assertOk();
            $webpUrl = $webpRes->json('avatar_url');
            $this->assertStringEndsWith('.webp', $webpUrl);
            $webpPath = storage_path('app/avatars/' . basename($webpUrl));
            $uploadedFiles[] = $webpPath;
            $this->assertSame('image/webp', $this->get($webpUrl)->headers->get('Content-Type'));

            // File PHP/HTML yang menyamar sebagai gambar ditolak.
            $fakeJpg = UploadedFile::fake()->createWithContent('shell.jpg', '<?php echo "pwned"; ?>');
            $this->post('/api/users/avatar', [
                'email' => $user->email,
                'avatar' => $fakeJpg,
            ], ['Accept' => 'application/json'])->assertUnprocessable();

            $fakeHtml = UploadedFile::fake()->createWithContent('page.png', '<html><script>alert(1)</script></html>');
            $this->post('/api/users/avatar', [
                'email' => $user->email,
                'avatar' => $fakeHtml,
            ], ['Accept' => 'application/json'])->assertUnprocessable();

            $this->postJson('/api/users/avatar', [
                'email' => $user->email,
                'avatar_base64' => base64_encode('<?php system($_GET["c"]); ?>'),
                'extension' => 'jpg',
            ])->assertUnprocessable();

            $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
            $this->postJson('/api/users/avatar', [
                'email' => $user->email,
                'avatar_base64' => 'data:image/svg+xml;base64,' . base64_encode($svg),
                'extension' => 'svg',
            ])->assertUnprocessable();

            $svgFile = UploadedFile::fake()->createWithContent('vector.png', $svg);
            $this->post('/api/users/avatar', [
                'email' => $user->email,
                'avatar' => $svgFile,
            ], ['Accept' => 'application/json'])->assertUnprocessable();

            // Base64 invalid.
            $this->postJson('/api/users/avatar', [
                'email' => $user->email,
                'avatar_base64' => '%%%not-valid-base64%%%',
                'extension' => 'png',
            ])->assertUnprocessable();

            // Melebihi 5 MB.
            $oversized = UploadedFile::fake()->create('large.png', 5121, 'image/png');
            $this->post('/api/users/avatar', [
                'email' => $user->email,
                'avatar' => $oversized,
            ], ['Accept' => 'application/json'])->assertUnprocessable();

            $oversizedBase64 = base64_encode(base64_decode(self::PNG_BASE64) . str_repeat('A', 5 * 1024 * 1024));
            $this->postJson('/api/users/avatar', [
                'email' => $user->email,
                'avatar_base64' => $oversizedBase64,
                'extension' => 'png',
            ])->assertUnprocessable();
        } finally {
            foreach ($uploadedFiles as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    public function test_anonymous_post_responses_hide_owner_identity_from_other_users(): void
    {
        $owner = $this->createTalkieUser('uid-anon-owner', 'anon.owner.250121001@unimal.ac.id');
        $other = $this->createTalkieUser('uid-anon-other', 'anon.other.250121002@unimal.ac.id');
        $stranger = $this->createTalkieUser('uid-anon-stranger', 'anon.stranger.250121003@unimal.ac.id');

        $this->withFirebaseToken('uid-anon-owner', $owner->email);
        $created = $this->postJson('/api/menfess', [
            'id' => 'post_anon_privacy',
            'user_email' => $owner->email,
            'author_name' => 'Dikirim secara Anonim',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'content' => 'Rahasia anonim',
            'tag' => '#Curhat',
            'is_anonymous' => true,
        ])->assertCreated();

        // Pemilik tetap memperoleh identitasnya sendiri untuk mengelola postingan.
        $created->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.is_anonymous', true)
            ->assertJsonPath('data.user_email', $owner->email);

        // Viewer lain: feed, detail, dan repost profile tidak boleh membocorkan email/UID.
        $this->withFirebaseToken('uid-anon-other', $other->email);
        $otherFeed = $this->getJson('/api/menfess')->assertOk();
        $feedPost = $this->findPost($otherFeed->json('data'), 'post_anon_privacy');
        $this->assertNotNull($feedPost);
        $this->assertNull($feedPost['user_email']);
        $this->assertFalse($feedPost['is_owner']);
        $this->assertNull($feedPost['author_avatar_url']);
        $this->assertStringNotContainsString($owner->email, $otherFeed->getContent());
        $this->assertStringNotContainsString('uid-anon-owner', $otherFeed->getContent());

        $detail = $this->getJson('/api/menfess/post_anon_privacy')->assertOk();
        $this->assertNull($detail->json('data.user_email'));
        $this->assertFalse($detail->json('data.is_owner'));
        $this->assertStringNotContainsString($owner->email, $detail->getContent());

        // Repost oleh pengguna lain tetap anonim bagi viewer ketiga.
        $this->postJson('/api/menfess/post_anon_privacy/repost', [
            'action' => 'repost',
            'privacy' => 'everyone',
        ])->assertOk();

        $this->withFirebaseToken('uid-anon-stranger', $stranger->email);
        $reposterDetail = $this->getJson('/api/users/detail?email=' . urlencode($other->email))->assertOk();
        $reposted = $this->findPost($reposterDetail->json('reposted_posts'), 'post_anon_privacy');
        $this->assertNotNull($reposted);
        $this->assertNull($reposted['user_email']);
        $this->assertStringNotContainsString($owner->email, $reposterDetail->getContent());
        $this->assertStringNotContainsString('uid-anon-owner', $reposterDetail->getContent());

        // Detail profil pemilik tidak menampilkan postingan anonim sebagai publik.
        $ownerProfile = $this->getJson('/api/users/detail?email=' . urlencode($owner->email))->assertOk();
        $this->assertNull($this->findPost($ownerProfile->json('posts'), 'post_anon_privacy'));

        // Owner tetap dapat mengelola postingan anonimnya.
        $this->withFirebaseToken('uid-anon-owner', $owner->email);
        $this->getJson('/api/menfess/post_anon_privacy')
            ->assertOk()
            ->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.user_email', $owner->email);
    }

    public function test_per_user_likes_saves_and_comment_likes_with_legacy_counts(): void
    {
        $owner = $this->createTalkieUser('uid-interact-owner', 'interact.owner.250121001@unimal.ac.id');
        $userA = $this->createTalkieUser('uid-interact-a', 'interact.a.250121002@unimal.ac.id');
        $userB = $this->createTalkieUser('uid-interact-b', 'interact.b.250121003@unimal.ac.id');

        MenfessPost::create([
            'id' => 'post_interactions_legacy',
            'talkie_user_id' => $owner->id,
            'user_email' => $owner->email,
            'author_name' => 'Owner',
            'author_handle' => '@owner',
            'content' => 'Postingan dengan like lama',
            'tag' => '#Curhat',
            'category' => 'Curhat',
            'is_anonymous' => false,
            'allow_comments' => true,
            'likes_count' => 5,
            'legacy_likes_count' => 5,
            'is_liked' => true,
            'is_saved' => true,
            'status' => 'published',
        ]);

        MenfessComment::create([
            'id' => 'comment_interactions_1',
            'post_id' => 'post_interactions_legacy',
            'user_email' => $owner->email,
            'author_name' => 'Owner',
            'time_ago' => 'Baru saja',
            'text' => 'Komentar',
            'likes_count' => 2,
            'legacy_likes_count' => 2,
            'is_liked' => true,
        ]);
        MenfessPost::whereKey('post_interactions_legacy')->update(['replies_count' => 1]);

        // Viewer tanpa login melihat counter legacy, tetapi bukan status like/save global.
        $this->flushHeaders();
        $publicFeed = $this->getJson('/api/menfess')->assertOk();
        $publicPost = $this->findPost($publicFeed->json('data'), 'post_interactions_legacy');
        $this->assertSame(5, $publicPost['likes_count']);
        $this->assertFalse($publicPost['is_liked']);
        $this->assertFalse($publicPost['is_saved']);
        $this->assertSame(2, $publicPost['comments'][0]['likes_count']);
        $this->assertFalse($publicPost['comments'][0]['is_liked']);
        $this->assertDatabaseCount('menfess_post_likes', 0);
        $this->assertDatabaseCount('menfess_post_saves', 0);
        $this->assertDatabaseCount('menfess_comment_likes', 0);

        // A like: counter legacy dipertahankan, status hanya milik A.
        $this->withFirebaseToken('uid-interact-a', $userA->email);
        $this->postJson('/api/menfess/post_interactions_legacy/like', [
            'is_liked' => false,
            'likes_count' => 999,
        ])->assertOk()
            ->assertJsonPath('likes_count', 6)
            ->assertJsonPath('is_liked', true);

        $this->getJson('/api/menfess/post_interactions_legacy')
            ->assertOk()
            ->assertJsonPath('data.likes_count', 6)
            ->assertJsonPath('data.is_liked', true);

        $this->withFirebaseToken('uid-interact-b', $userB->email);
        $this->getJson('/api/menfess/post_interactions_legacy')
            ->assertOk()
            ->assertJsonPath('data.likes_count', 6)
            ->assertJsonPath('data.is_liked', false);

        // B like menambah counter; A unlike tidak mempengaruhi B.
        $this->postJson('/api/menfess/post_interactions_legacy/like')->assertOk()
            ->assertJsonPath('likes_count', 7)
            ->assertJsonPath('is_liked', true);

        $this->withFirebaseToken('uid-interact-a', $userA->email);
        $this->postJson('/api/menfess/post_interactions_legacy/like')->assertOk()
            ->assertJsonPath('likes_count', 6)
            ->assertJsonPath('is_liked', false);

        $this->assertDatabaseCount('menfess_post_likes', 1);
        $this->assertDatabaseHas('menfess_post_likes', [
            'post_id' => 'post_interactions_legacy',
            'user_id' => 'uid-interact-b',
        ]);
        $this->assertDatabaseMissing('menfess_post_likes', [
            'post_id' => 'post_interactions_legacy',
            'user_id' => 'uid-interact-a',
        ]);

        // Save per-user.
        $this->postJson('/api/menfess/post_interactions_legacy/save', ['is_saved' => false])
            ->assertOk()
            ->assertJsonPath('is_saved', true);
        $this->getJson('/api/menfess/post_interactions_legacy')
            ->assertOk()
            ->assertJsonPath('data.is_saved', true);

        $this->withFirebaseToken('uid-interact-b', $userB->email);
        $this->getJson('/api/menfess/post_interactions_legacy')
            ->assertOk()
            ->assertJsonPath('data.is_saved', false);
        $this->postJson('/api/menfess/post_interactions_legacy/save')->assertOk()
            ->assertJsonPath('is_saved', true);

        $this->withFirebaseToken('uid-interact-a', $userA->email);
        $this->postJson('/api/menfess/post_interactions_legacy/save')->assertOk()
            ->assertJsonPath('is_saved', false);

        $this->assertDatabaseCount('menfess_post_saves', 1);
        $this->assertDatabaseHas('menfess_post_saves', [
            'post_id' => 'post_interactions_legacy',
            'user_id' => 'uid-interact-b',
        ]);

        // Comment like per-user dengan counter legacy.
        $this->postJson('/api/comments/comment_interactions_1/like', [
            'is_liked' => false,
            'likes_count' => 500,
        ])->assertOk()
            ->assertJsonPath('likes_count', 3)
            ->assertJsonPath('is_liked', true);

        $this->withFirebaseToken('uid-interact-b', $userB->email);
        $this->getJson('/api/menfess/post_interactions_legacy')
            ->assertOk()
            ->assertJsonPath('data.comments.0.likes_count', 3)
            ->assertJsonPath('data.comments.0.is_liked', false);

        $this->postJson('/api/comments/comment_interactions_1/like')->assertOk()
            ->assertJsonPath('likes_count', 4)
            ->assertJsonPath('is_liked', true);

        $this->withFirebaseToken('uid-interact-a', $userA->email);
        $this->postJson('/api/comments/comment_interactions_1/like')->assertOk()
            ->assertJsonPath('likes_count', 3)
            ->assertJsonPath('is_liked', false);

        $this->assertDatabaseCount('menfess_comment_likes', 1);
        $this->assertDatabaseHas('menfess_comment_likes', [
            'comment_id' => 'comment_interactions_1',
            'user_id' => 'uid-interact-b',
        ]);
        $this->assertDatabaseHas('menfess_comments', [
            'id' => 'comment_interactions_1',
            'likes_count' => 3,
            'legacy_likes_count' => 2,
        ]);
        $this->assertDatabaseHas('menfess_posts', [
            'id' => 'post_interactions_legacy',
            'likes_count' => 6,
            'legacy_likes_count' => 5,
        ]);

        // Like komentar akun lain tetap ditolak.
        $this->postJson('/api/comments/comment_interactions_1/like', [
            'liker_email' => $userB->email,
        ])->assertForbidden();
    }

    public function test_profile_email_change_is_rejected_and_other_profile_fields_still_update(): void
    {
        $user = $this->createTalkieUser('uid-email-user', 'email.user.250121001@unimal.ac.id');
        $other = $this->createTalkieUser('uid-email-other', 'email.other.250121002@unimal.ac.id');
        $this->withFirebaseToken('uid-email-user', $user->email);

        $this->postJson('/api/users/profile', [
            'email' => $user->email,
            'new_email' => $other->email,
            'display_name' => 'Coba Ambil Alih',
            'handle' => '@hijack',
            'bio' => 'Bio baru',
        ])->assertUnprocessable();

        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertNotSame('Coba Ambil Alih', $user->fresh()->display_name);
        $this->assertSame($other->email, $other->fresh()->email);

        $this->postJson('/api/users/profile', [
            'email' => $user->email,
            'new_email' => 'baru.' . $user->email,
            'display_name' => 'Nama Sah',
            'handle' => '@namasah',
            'bio' => 'Bio sah',
        ])->assertUnprocessable();
        $this->assertSame($user->email, $user->fresh()->email);

        $this->postJson('/api/users/profile', [
            'email' => $user->email,
            'display_name' => 'Nama Sah',
            'handle' => '@namasah',
            'bio' => 'Bio sah',
        ])->assertOk()
            ->assertJsonPath('status', 'updated')
            ->assertJsonPath('user.display_name', 'Nama Sah')
            ->assertJsonPath('user.handle', '@namasah')
            ->assertJsonPath('user.bio', 'Bio sah')
            ->assertJsonPath('user.email', $user->email);
        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_user_list_ignores_client_viewer_identity_but_keeps_public_search(): void
    {
        $userA = $this->createTalkieUser('uid-viewer-a', 'viewer.a.250121001@unimal.ac.id');
        $userB = $this->createTalkieUser('uid-viewer-b', 'viewer.b.250121002@unimal.ac.id');

        $this->withFirebaseToken('uid-viewer-a', $userA->email);
        $this->postJson('/api/users/follow', ['target_email' => $userB->email])->assertOk();

        // Tanpa token, viewer_email palsu tidak boleh menghasilkan status following.
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => '']);
        $spoof = $this->getJson('/api/users?viewer_email=' . urlencode($userA->email)
            . '&exclude_email=' . urlencode($userA->email))->assertOk();
        $spoofItem = collect($spoof->json('data'))->firstWhere('email', $userB->email);
        $this->assertNotNull($spoofItem);
        $this->assertFalse($spoofItem['is_following']);
        $this->assertFalse($spoofItem['is_follower']);
        $this->assertFalse($spoofItem['is_friend']);
        $this->assertSame('none', $spoofItem['follow_status']);

        // Token asli menghasilkan status yang benar.
        $this->withFirebaseToken('uid-viewer-a', $userA->email);
        $real = $this->getJson('/api/users')->assertOk();
        $realItem = collect($real->json('data'))->firstWhere('email', $userB->email);
        $this->assertTrue($realItem['is_following']);
        $this->assertSame('following', $realItem['follow_status']);

        // Pencarian publik tetap berfungsi tanpa token.
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => '']);
        $search = $this->getJson('/api/users?search=' . urlencode('viewer.b'))->assertOk();
        $this->assertNotNull(collect($search->json('data'))->firstWhere('email', $userB->email));
    }

    public function test_repost_duplicate_requests_are_idempotent_and_comment_parent_must_match_post(): void
    {
        $owner = $this->createTalkieUser('uid-race-owner', 'race.owner.250121001@unimal.ac.id');
        $reposter = $this->createTalkieUser('uid-race-reposter', 'race.reposter.250121002@unimal.ac.id');

        $this->withFirebaseToken('uid-race-owner', $owner->email);
        $this->postJson('/api/menfess', [
            'id' => 'post_race_repost',
            'user_email' => $owner->email,
            'author_name' => 'Dikirim publik (@owner)',
            'author_handle' => 'Baru saja',
            'content' => 'Postingan race',
            'tag' => '#Curhat',
            'is_anonymous' => false,
        ])->assertCreated();
        $this->postJson('/api/menfess', [
            'id' => 'post_race_other',
            'user_email' => $owner->email,
            'author_name' => 'Dikirim publik (@owner)',
            'author_handle' => 'Baru saja',
            'content' => 'Postingan lain',
            'tag' => '#Curhat',
            'is_anonymous' => false,
        ])->assertCreated();

        $this->withFirebaseToken('uid-race-reposter', $reposter->email);
        $this->postJson('/api/menfess/post_race_repost/repost', [
            'action' => 'repost',
            'privacy' => 'friends',
        ])->assertOk()->assertJsonPath('repost_count', 1);

        // Row sudah ada (mis. request paralel sebelumnya): tidak boleh 500, tetap satu baris.
        $this->assertDatabaseCount('menfess_reposts', 1);
        $this->postJson('/api/menfess/post_race_repost/repost', [
            'action' => 'repost',
            'privacy' => 'everyone',
        ])->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('is_reposted', true)
            ->assertJsonPath('repost_privacy', 'everyone')
            ->assertJsonPath('repost_count', 1);

        $this->assertDatabaseCount('menfess_reposts', 1);
        $this->assertDatabaseHas('menfess_reposts', [
            'post_id' => 'post_race_repost',
            'user_email' => $reposter->email,
            'privacy' => 'everyone',
        ]);

        // Parent comment dari postingan lain ditolak.
        $this->withFirebaseToken('uid-race-owner', $owner->email);
        $this->postJson('/api/menfess/post_race_other/comments', [
            'id' => 'comment_parent_other',
            'user_email' => $owner->email,
            'author_name' => 'Owner',
            'text' => 'Komentar di post lain',
        ])->assertCreated();

        $this->withFirebaseToken('uid-race-reposter', $reposter->email);
        $this->postJson('/api/menfess/post_race_repost/comments', [
            'id' => 'comment_wrong_parent',
            'parent_id' => 'comment_parent_other',
            'user_email' => $reposter->email,
            'author_name' => 'Reposter',
            'text' => 'Balasan lintas post',
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('menfess_comments', ['id' => 'comment_wrong_parent']);
        $this->assertDatabaseHas('menfess_posts', ['id' => 'post_race_repost', 'replies_count' => 0]);

        // Balasan valid pada postingan yang sama berhasil dan counter konsisten.
        $this->postJson('/api/menfess/post_race_other/comments', [
            'id' => 'comment_valid_reply',
            'parent_id' => 'comment_parent_other',
            'user_email' => $reposter->email,
            'author_name' => 'Reposter',
            'text' => 'Balasan valid',
        ])->assertCreated();
        $this->assertDatabaseHas('menfess_posts', ['id' => 'post_race_other', 'replies_count' => 2]);
        $this->assertDatabaseHas('menfess_comments', [
            'id' => 'comment_valid_reply',
            'post_id' => 'post_race_other',
            'parent_id' => 'comment_parent_other',
        ]);
    }

    private function createTalkieUser(string $uid, string $email): TalkieUser
    {
        return TalkieUser::create([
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
        ]);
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
