<?php

namespace App\Services;

use App\Models\TalkieUser;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FcmNotificationService
{
    public function notifyUser(
        string $recipientEmail,
        ?string $actorEmail,
        string $actorName,
        ?string $actorAvatarUrl,
        string $type,
        string $title,
        string $body,
        ?string $relatedPostId = null,
        ?string $relatedChatId = null,
    ): UserNotification {
        $cleanRecipient = strtolower(trim($recipientEmail));
        $cleanActor = $actorEmail ? strtolower(trim($actorEmail)) : null;

        $notification = UserNotification::create([
            'recipient_email' => $cleanRecipient,
            'actor_email' => $cleanActor,
            'actor_name' => $actorName,
            'actor_avatar_url' => $actorAvatarUrl,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'related_post_id' => $relatedPostId,
            'related_chat_id' => $relatedChatId,
            'is_read' => false,
        ]);

        $token = TalkieUser::where('email', $cleanRecipient)->value('fcm_token');
        if ($token) {
            $this->sendFcmPush(
                deviceToken: $token,
                title: $title,
                body: $body,
                data: [
                    'notification_id' => (string) $notification->id,
                    'type' => $type,
                    'actor_email' => $cleanActor ?? '',
                    'related_post_id' => $relatedPostId ?? '',
                    'related_chat_id' => $relatedChatId ?? '',
                ]
            );
        }

        return $notification;
    }

    public function sendFcmPush(
        string $deviceToken,
        string $title,
        string $body,
        array $data = []
    ): bool {
        $projectId = (string) config('services.firebase.project_id', 'talkie-9fdb2');
        $rawCredentialsJson = (string) config('services.firebase.credentials_json', '');
        $credentialsPath = (string) config('services.firebase.credentials', '');

        $credentialsData = null;
        if (trim($rawCredentialsJson) !== '') {
            $decoded = json_decode($rawCredentialsJson, true);
            if (is_array($decoded)) {
                $credentialsData = $decoded;
            }
        }

        if ($credentialsData === null) {
            if ($credentialsPath === '' || ! is_file($credentialsPath)) {
                $fallback = storage_path('app/firebase-credentials.json');
                if (is_file($fallback)) {
                    $credentialsPath = $fallback;
                } else {
                    return false;
                }
            }
            $decoded = json_decode((string) file_get_contents($credentialsPath), true);
            if (! is_array($decoded)) {
                return false;
            }
            $credentialsData = $decoded;
        }

        try {
            $accessToken = $this->getAccessToken($credentialsData);
            if (! $accessToken) {
                return false;
            }

            $response = Http::withToken($accessToken)
                ->timeout(6)
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                    'message' => [
                        'token' => $deviceToken,
                        'notification' => [
                            'title' => $title,
                            'body' => $body,
                        ],
                        'data' => array_map('strval', $data),
                        'android' => [
                            'priority' => 'high',
                            'notification' => [
                                'channel_id' => 'talkie_social_channel',
                                'sound' => 'default',
                            ],
                        ],
                    ],
                ]);

            if (! $response->successful()) {
                Log::warning('FCM push failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('FCM push exception: ' . $e->getMessage());
            return false;
        }
    }

    private function getAccessToken(array $json): ?string
    {
        return Cache::remember('fcm_oauth_access_token', 3000, function () use ($json) {
            if (empty($json['client_email']) || empty($json['private_key'])) {
                return null;
            }

            $now = time();
            $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $this->base64UrlEncode((string) json_encode([
                'iss' => $json['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            $signature = '';
            $unsigned = "{$header}.{$claims}";
            if (! openssl_sign($unsigned, $signature, $json['private_key'], OPENSSL_ALGO_SHA256)) {
                return null;
            }

            $jwt = $unsigned . '.' . $this->base64UrlEncode($signature);

            $tokenResponse = Http::asForm()->timeout(6)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if (! $tokenResponse->successful()) {
                return null;
            }

            return $tokenResponse->json('access_token');
        });
    }

    private function base64UrlEncode(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }
}
