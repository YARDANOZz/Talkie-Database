<?php

namespace Tests\Feature;

use App\Models\TalkieUser;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TalkieApiAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_protected_endpoints_require_firebase_id_token(): void
    {
        $requests = [
            ['POST', '/api/users/sync', ['email' => 'budi.250121099@unimal.ac.id']],
            ['POST', '/api/users/fcm-token', ['fcm_token' => 'device-token-123']],
            ['DELETE', '/api/users/fcm-token', []],
            ['POST', '/api/users/profile', ['display_name' => 'X', 'handle' => '@x']],
            ['POST', '/api/users/avatar', []],
            ['POST', '/api/users/follow', ['target_email' => 'target.250121001@unimal.ac.id']],
            ['POST', '/api/users/greet', ['recipient_email' => 'target.250121001@unimal.ac.id']],
            ['POST', '/api/menfess', [
                'author_name' => 'X',
                'author_handle' => '@x',
                'content' => 'Isi',
                'tag' => '#Curhat',
            ]],
            ['DELETE', '/api/menfess/post-1', []],
            ['POST', '/api/menfess/post-1/like', ['is_liked' => true]],
            ['POST', '/api/menfess/post-1/repost', ['action' => 'repost', 'privacy' => 'friends']],
            ['PATCH', '/api/menfess/post-1/repost', ['privacy' => 'only_me']],
            ['POST', '/api/menfess/post-1/save', ['is_saved' => true]],
            ['POST', '/api/menfess/post-1/comments', ['author_name' => 'X', 'text' => 'Isi']],
            ['PUT', '/api/comments/comment-1', ['text' => 'Ubah']],
            ['PATCH', '/api/comments/comment-1', ['text' => 'Ubah']],
            ['DELETE', '/api/comments/comment-1', []],
            ['POST', '/api/comments/comment-1/like', ['is_liked' => true]],
            ['GET', '/api/notifications', []],
            ['POST', '/api/notifications/read-all', ['viewer_email' => 'budi.250121099@unimal.ac.id']],
            ['POST', '/api/notifications/1/read', []],
        ];

        foreach ($requests as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload)
                ->assertUnauthorized()
                ->assertJsonStructure(['message']);
        }
    }

    public function test_invalid_expired_or_wrong_audience_tokens_are_rejected(): void
    {
        $user = $this->createTalkieUser([
            'firebase_uid' => 'uid-valid-user',
            'email' => 'valid.user.250121001@unimal.ac.id',
        ]);

        $wrongKeyToken = $this->makeFirebaseIdToken(
            'uid-valid-user',
            $user->email,
            [],
            $this->alternativeSigningKey()
        );

        $invalidTokens = [
            'wrong signature' => $wrongKeyToken,
            'expired' => $this->makeFirebaseIdToken('uid-valid-user', $user->email, [
                'iat' => time() - 7200,
                'auth_time' => time() - 7200,
                'exp' => time() - 3600,
            ]),
            'wrong audience' => $this->makeFirebaseIdToken('uid-valid-user', $user->email, [
                'aud' => 'other-firebase-project',
            ]),
            'wrong issuer' => $this->makeFirebaseIdToken('uid-valid-user', $user->email, [
                'iss' => 'https://securetoken.google.com/other-firebase-project',
            ]),
            'empty subject' => $this->makeFirebaseIdToken('uid-valid-user', $user->email, [
                'sub' => '',
            ]),
        ];

        foreach ($invalidTokens as $token) {
            $this->withToken($token)
                ->getJson('/api/notifications')
                ->assertUnauthorized();
        }

        $this->withFirebaseToken('uid-valid-user', $user->email)
            ->getJson('/api/notifications')
            ->assertOk();
    }

    public function test_jwks_unavailable_returns_service_unavailable(): void
    {
        Cache::flush();
        $this->firebaseJwksAvailable = false;

        $token = $this->makeFirebaseIdToken('uid-jwks-down', 'jwks.down.250121001@unimal.ac.id');

        $this->withToken($token)
            ->getJson('/api/notifications')
            ->assertStatus(503)
            ->assertJsonStructure(['message']);
    }

    public function test_sync_uses_verified_firebase_uid_and_ignores_spoofed_identity(): void
    {
        $victim = $this->createTalkieUser([
            'firebase_uid' => 'uid-victim',
            'email' => 'victim.250121001@unimal.ac.id',
            'display_name' => 'Victim Name',
            'handle' => '@victim',
        ]);

        $attackerEmail = 'attacker.250121002@unimal.ac.id';
        $this->withFirebaseToken('uid-attacker', $attackerEmail);

        $syncRes = $this->postJson('/api/users/sync', [
            'email' => $victim->email,
            'firebase_uid' => 'uid-victim',
            'display_name' => 'Attacker Name',
            'handle' => '@attacker',
        ]);

        $syncRes->assertOk()
            ->assertJsonPath('status', 'synced')
            ->assertJsonPath('user.email', $attackerEmail);

        $syncedUser = $syncRes->json('user');
        $this->assertArrayNotHasKey('firebase_uid', $syncedUser);
        $this->assertArrayNotHasKey('fcm_token', $syncedUser);
        $this->assertArrayNotHasKey('fcm_platform', $syncedUser);

        $this->assertDatabaseHas('talkie_users', [
            'email' => $attackerEmail,
            'firebase_uid' => 'uid-attacker',
        ]);
        $this->assertDatabaseHas('talkie_users', [
            'id' => $victim->id,
            'email' => $victim->email,
            'firebase_uid' => 'uid-victim',
            'display_name' => 'Victim Name',
        ]);

        $legacy = $this->createTalkieUser([
            'email' => 'legacy.250121003@unimal.ac.id',
            'display_name' => 'Legacy Name',
        ]);
        $this->withFirebaseToken('uid-legacy', $legacy->email);
        $this->postJson('/api/users/sync', ['display_name' => 'Replacement Name'])
            ->assertOk();

        $legacy->refresh();
        $this->assertSame('uid-legacy', $legacy->firebase_uid);
        $this->assertSame('Legacy Name', $legacy->display_name);

        $bound = $this->createTalkieUser([
            'firebase_uid' => 'uid-bound-owner',
            'email' => 'bound.250121004@unimal.ac.id',
        ]);
        $this->withFirebaseToken('uid-other-account', $bound->email);
        $this->postJson('/api/users/sync', ['display_name' => 'Hijack Attempt'])
            ->assertStatus(409);

        $this->withFirebaseToken('uid-without-email');
        $this->postJson('/api/users/sync', ['display_name' => 'No Email User'])
            ->assertStatus(422);
        $this->assertDatabaseMissing('talkie_users', ['firebase_uid' => 'uid-without-email']);
    }

    public function test_fcm_token_registration_uses_authenticated_identity(): void
    {
        $victim = $this->createTalkieUser([
            'firebase_uid' => 'uid-victim-fcm',
            'email' => 'victim.fcm.250121001@unimal.ac.id',
        ]);
        $attacker = $this->createTalkieUser([
            'firebase_uid' => 'uid-attacker-fcm',
            'email' => 'attacker.fcm.250121002@unimal.ac.id',
        ]);

        $this->withFirebaseToken('uid-attacker-fcm', $attacker->email);
        $this->postJson('/api/users/fcm-token', [
            'email' => $victim->email,
            'fcm_token' => 'attacker-device-token',
            'platform' => 'android',
        ])->assertOk()->assertJsonPath('status', 'ok');

        $this->assertSame('attacker-device-token', $attacker->fresh()->fcm_token);
        $this->assertSame('android', $attacker->fresh()->fcm_platform);
        $this->assertNull($victim->fresh()->fcm_token);

        $this->withFirebaseToken('uid-ghost-user', 'ghost.250121003@unimal.ac.id');
        $this->postJson('/api/users/fcm-token', [
            'fcm_token' => 'ghost-device-token',
            'platform' => 'android',
        ])->assertNotFound();
    }

    public function test_fcm_token_release_is_scoped_and_reassigning_token_detaches_previous_account(): void
    {
        $first = $this->createTalkieUser([
            'firebase_uid' => 'uid-first-fcm',
            'email' => 'first.fcm.250121001@unimal.ac.id',
        ]);
        $second = $this->createTalkieUser([
            'firebase_uid' => 'uid-second-fcm',
            'email' => 'second.fcm.250121002@unimal.ac.id',
        ]);
        $third = $this->createTalkieUser([
            'firebase_uid' => 'uid-third-fcm',
            'email' => 'third.fcm.250121003@unimal.ac.id',
        ]);

        $this->withFirebaseToken('uid-first-fcm', $first->email);
        $this->postJson('/api/users/fcm-token', [
            'fcm_token' => 'shared-device-token',
            'platform' => 'android',
        ])->assertOk();

        $this->withFirebaseToken('uid-second-fcm', $second->email);
        $this->postJson('/api/users/fcm-token', [
            'fcm_token' => 'shared-device-token',
            'platform' => 'android',
        ])->assertOk();

        $this->assertNull($first->fresh()->fcm_token);
        $this->assertNull($first->fresh()->fcm_platform);
        $this->assertSame('shared-device-token', $second->fresh()->fcm_token);

        $this->withFirebaseToken('uid-third-fcm', $third->email);
        $this->postJson('/api/users/fcm-token', [
            'fcm_token' => 'third-device-token',
            'platform' => 'ios',
        ])->assertOk();

        $this->deleteJson('/api/users/fcm-token', [
            'email' => $second->email,
            'fcm_token' => 'shared-device-token',
        ])->assertOk()->assertJsonPath('status', 'ok');

        $this->assertNull($third->fresh()->fcm_token);
        $this->assertNull($third->fresh()->fcm_platform);
        $this->assertSame('shared-device-token', $second->fresh()->fcm_token);
        $this->assertSame('android', $second->fresh()->fcm_platform);

        $this->withFirebaseToken('uid-second-fcm', $second->email);
        $this->deleteJson('/api/users/fcm-token')->assertOk();
        $this->assertNull($second->fresh()->fcm_token);
        $this->assertNull($second->fresh()->fcm_platform);

        $this->withFirebaseToken('uid-ghost-fcm', 'ghost.fcm.250121099@unimal.ac.id');
        $this->deleteJson('/api/users/fcm-token')->assertNotFound();
    }

    public function test_notification_endpoints_are_scoped_to_authenticated_user(): void
    {
        $owner = $this->createTalkieUser([
            'firebase_uid' => 'uid-notif-owner',
            'email' => 'owner.notif.250121001@unimal.ac.id',
        ]);
        $other = $this->createTalkieUser([
            'firebase_uid' => 'uid-notif-other',
            'email' => 'other.notif.250121002@unimal.ac.id',
        ]);

        $ownerNotif = $this->createNotification($owner->email, 'Owner pertama');
        $otherNotif = $this->createNotification($other->email, 'Other pertama');

        $this->withFirebaseToken('uid-notif-other', $other->email);

        $otherRes = $this->getJson('/api/notifications?viewer_email=' . urlencode($owner->email));
        $otherRes->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $otherNotif->id)
            ->assertJsonPath('data.0.recipient_email', $other->email);

        $this->assertSame([$other->email], collect($otherRes->json('data'))->pluck('recipient_email')->all());

        $this->postJson("/api/notifications/{$ownerNotif->id}/read")->assertNotFound();
        $this->assertFalse($ownerNotif->fresh()->is_read);

        $this->postJson("/api/notifications/{$otherNotif->id}/read")->assertOk();
        $this->assertTrue($otherNotif->fresh()->is_read);

        $ownerSecond = $this->createNotification($owner->email, 'Owner kedua');
        $otherSecond = $this->createNotification($other->email, 'Other kedua');

        $this->withFirebaseToken('uid-notif-owner', $owner->email);
        $ownerRes = $this->getJson('/api/notifications');
        $ownerRes->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonCount(2, 'data');
        $this->assertSame([$owner->email], collect($ownerRes->json('data'))->pluck('recipient_email')->unique()->values()->all());

        $this->withFirebaseToken('uid-notif-other', $other->email);
        $this->postJson('/api/notifications/read-all', [
            'viewer_email' => $owner->email,
        ])->assertOk();

        $this->assertFalse($ownerSecond->fresh()->is_read);
        $this->assertFalse($ownerNotif->fresh()->is_read);
        $this->assertTrue($otherSecond->fresh()->is_read);

        $this->withFirebaseToken('uid-notif-owner', $owner->email);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 2);
    }

    public function test_profile_and_sync_responses_do_not_expose_firebase_uid_or_fcm_fields(): void
    {
        $user = $this->createTalkieUser([
            'firebase_uid' => 'uid-secret-profile',
            'email' => 'secret.profile.250121001@unimal.ac.id',
            'display_name' => 'Secret Profile',
            'handle' => '@secret',
            'fcm_token' => 'very-secret-fcm-token',
            'fcm_platform' => 'android',
        ]);

        $profileRes = $this->getJson('/api/users/profile?email=' . urlencode($user->email))
            ->assertOk();

        $profile = $profileRes->json('user');
        $this->assertArrayNotHasKey('firebase_uid', $profile);
        $this->assertArrayNotHasKey('fcm_token', $profile);
        $this->assertArrayNotHasKey('fcm_platform', $profile);

        $this->withFirebaseToken('uid-secret-profile', $user->email);
        $syncRes = $this->postJson('/api/users/sync', [
            'display_name' => 'Updated Secret Profile',
        ])->assertOk();

        $synced = $syncRes->json('user');
        $this->assertArrayNotHasKey('firebase_uid', $synced);
        $this->assertArrayNotHasKey('fcm_token', $synced);
        $this->assertArrayNotHasKey('fcm_platform', $synced);

        $this->getJson('/api/users')
            ->assertOk()
            ->assertJsonMissing(['firebase_uid' => 'uid-secret-profile'])
            ->assertJsonMissing(['fcm_token' => 'very-secret-fcm-token']);

        $user->refresh();
        $this->assertSame('uid-secret-profile', $user->firebase_uid);
        $this->assertSame('very-secret-fcm-token', $user->fcm_token);
        $this->assertSame('android', $user->fcm_platform);
    }

    private function createTalkieUser(array $attributes): TalkieUser
    {
        return TalkieUser::create(array_merge([
            'campus_short_name' => 'Unimal',
            'campus_full_name' => 'Universitas Malikussaleh',
            'angkatan' => '25',
            'nim_masked' => '250121***',
            'role_label' => "Mahasiswa Unimal '25",
            'status' => 'active',
            'last_seen_at' => now(),
        ], $attributes));
    }

    private function createNotification(string $recipientEmail, string $title): UserNotification
    {
        return UserNotification::create([
            'recipient_email' => $recipientEmail,
            'actor_email' => 'actor.250121099@unimal.ac.id',
            'actor_name' => 'Actor',
            'type' => 'follow',
            'title' => $title,
            'body' => 'Body for ' . $title,
            'is_read' => false,
        ]);
    }
}
