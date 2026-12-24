<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\MenfessComment;
use App\Models\MenfessPost;
use App\Models\TalkieUser;
use App\Models\UserFollow;
use App\Models\UserNotification;
use App\Services\FcmNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TalkieApiController extends Controller
{
    public function health(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'app' => 'Talkie Database API',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    public function serveAvatar(string $filename): BinaryFileResponse|JsonResponse
    {
        $safe = basename($filename);
        $path = public_path('uploads/avatars/' . $safe);
        if (! is_file($path)) {
            return response()->json(['message' => 'Avatar not found'], 404);
        }

        return response()->file($path, [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function getUsers(Request $request): JsonResponse
    {
        $viewerEmail = strtolower(trim((string) (
            $request->query('viewer_email') ?: $request->query('exclude_email', '')
        )));
        $search = strtolower(trim((string) $request->query('search', '')));

        $query = TalkieUser::where('status', 'active')->orderByDesc('last_seen_at');
        if ($viewerEmail !== '') {
            $query->where('email', '!=', $viewerEmail);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('display_name', 'like', "%{$search}%")
                    ->orWhere('handle', 'like', "%{$search}%")
                    ->orWhere('campus_short_name', 'like', "%{$search}%");
            });
        }

        $followingSet = [];
        $followerSet = [];
        if ($viewerEmail !== '') {
            $followingSet = UserFollow::where('follower_email', $viewerEmail)
                ->pluck('following_email')
                ->map(fn ($e) => strtolower((string) $e))
                ->flip()
                ->all();
            $followerSet = UserFollow::where('following_email', $viewerEmail)
                ->pluck('follower_email')
                ->map(fn ($e) => strtolower((string) $e))
                ->flip()
                ->all();
        }

        $users = $query->get()->map(function (TalkieUser $u) use ($followingSet, $followerSet) {
            $email = strtolower($u->email);
            $isFollowing = isset($followingSet[$email]);
            $isFollower = isset($followerSet[$email]);
            $isFriend = $isFollowing && $isFollower;

            return array_merge($this->formatUserSummary($u), [
                'is_following' => $isFollowing,
                'is_follower' => $isFollower,
                'is_friend' => $isFriend,
                'follow_status' => $this->resolveFollowStatus($isFollowing, $isFollower),
            ]);
        })->sortByDesc(function (array $item) {
            // Prioritaskan Teman, lalu Follow Back, lalu Following, lalu user lainnya
            return match ($item['follow_status']) {
                'friends' => 3,
                'follow_back' => 2,
                'following' => 1,
                default => 0,
            };
        })->values();

        return response()->json(['data' => $users]);
    }

    public function getUserDetail(Request $request): JsonResponse
    {
        $targetEmail = strtolower(trim((string) $request->query('email', '')));
        $viewerEmail = strtolower(trim((string) $request->query('viewer_email', '')));

        if ($targetEmail === '') {
            return response()->json(['message' => 'Email is required'], 422);
        }

        $user = TalkieUser::where('email', $targetEmail)->first();
        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $counts = $this->getFollowCounts($targetEmail);
        $isFollowing = $viewerEmail !== '' && UserFollow::where('follower_email', $viewerEmail)
            ->where('following_email', $targetEmail)
            ->exists();
        $isFollower = $viewerEmail !== '' && UserFollow::where('follower_email', $targetEmail)
            ->where('following_email', $viewerEmail)
            ->exists();
        $isFriend = $isFollowing && $isFollower;

        $postsQuery = MenfessPost::where('status', 'published')
            ->where('user_email', $targetEmail)
            ->where('is_anonymous', false)
            ->with(['talkieUser', 'comments.replies'])
            ->orderByDesc('created_at');

        $posts = $postsQuery->get();
        $avatarMap = $this->buildAvatarMapFromPosts($posts);

        $totalMenfessCount = MenfessPost::where('status', 'published')
            ->where('user_email', $targetEmail)
            ->count();
        $totalLikes = (int) MenfessPost::where('status', 'published')
            ->where('user_email', $targetEmail)
            ->sum('likes_count');

        return response()->json([
            'user' => array_merge($this->formatUserSummary($user), [
                'is_following' => $isFollowing,
                'is_follower' => $isFollower,
                'is_friend' => $isFriend,
                'follow_status' => $this->resolveFollowStatus($isFollowing, $isFollower),
                'followers_count' => $counts['followers_count'],
                'following_count' => $counts['following_count'],
                'friends_count' => $counts['friends_count'],
                'menfess_count' => $totalMenfessCount,
                'likes_count' => $totalLikes,
            ]),
            'posts' => $posts->map(
                fn (MenfessPost $p) => $this->formatPost($p, $viewerEmail, $avatarMap)
            )->values(),
        ]);
    }

    public function toggleFollow(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'follower_email' => ['required', 'email'],
            'target_email' => ['required', 'email'],
            'action' => ['nullable', 'in:follow,unfollow,toggle'],
        ]);

        $followerEmail = strtolower(trim($validated['follower_email']));
        $targetEmail = strtolower(trim($validated['target_email']));
        $action = $validated['action'] ?? 'toggle';

        if ($followerEmail === $targetEmail) {
            return response()->json(['message' => 'Tidak bisa mengikuti akun sendiri.'], 422);
        }

        $existing = UserFollow::where('follower_email', $followerEmail)
            ->where('following_email', $targetEmail)
            ->first();

        if ($action === 'follow') {
            if (! $existing) {
                UserFollow::create([
                    'follower_email' => $followerEmail,
                    'following_email' => $targetEmail,
                ]);
            }
            $isFollowing = true;
        } elseif ($action === 'unfollow') {
            if ($existing) {
                $existing->delete();
            }
            $isFollowing = false;
        } else {
            if ($existing) {
                $existing->delete();
                $isFollowing = false;
            } else {
                UserFollow::create([
                    'follower_email' => $followerEmail,
                    'following_email' => $targetEmail,
                ]);
                $isFollowing = true;
            }
        }

        $isFollower = UserFollow::where('follower_email', $targetEmail)
            ->where('following_email', $followerEmail)
            ->exists();
        $isFriend = $isFollowing && $isFollower;
        $targetCounts = $this->getFollowCounts($targetEmail);
        $viewerCounts = $this->getFollowCounts($followerEmail);

        if ($isFollowing) {
            $actor = TalkieUser::where('email', $followerEmail)->first();
            $actorName = $actor?->display_name ?: explode('@', $followerEmail)[0];
            $notifType = $isFriend ? 'follow_back' : 'follow';
            $notifTitle = $isFriend ? 'Teman Baru!' : 'Pengikut Baru';
            $notifBody = $isFriend
                ? "{$actorName} mengikuti balik kamu! Kalian sekarang berteman."
                : "{$actorName} mulai mengikutimu.";

            app(FcmNotificationService::class)->notifyUser(
                recipientEmail: $targetEmail,
                actorEmail: $followerEmail,
                actorName: $actorName,
                actorAvatarUrl: $actor?->avatar_url,
                type: $notifType,
                title: $notifTitle,
                body: $notifBody,
            );
        }

        return response()->json([
            'status' => 'ok',
            'is_following' => $isFollowing,
            'is_follower' => $isFollower,
            'is_friend' => $isFriend,
            'follow_status' => $this->resolveFollowStatus($isFollowing, $isFollower),
            'target_counts' => $targetCounts,
            'viewer_counts' => $viewerCounts,
        ]);
    }

    public function getUserProfile(Request $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->query('email', '')));
        if ($email === '') {
            return response()->json(['message' => 'Email is required'], 422);
        }

        $user = TalkieUser::where('email', $email)->first();
        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $counts = $this->getFollowCounts($email);

        return response()->json([
            'user' => array_merge($user->toArray(), $counts),
        ]);
    }

    public function syncUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'handle' => ['nullable', 'string', 'max:100'],
            'display_name' => ['nullable', 'string', 'max:150'],
            'bio' => ['nullable', 'string', 'max:255'],
            'avatar_url' => ['nullable', 'string', 'max:255'],
            'campus_short_name' => ['nullable', 'string', 'max:50'],
            'campus_full_name' => ['nullable', 'string', 'max:191'],
            'angkatan' => ['nullable', 'string', 'max:10'],
            'nim_masked' => ['nullable', 'string', 'max:30'],
            'role_label' => ['nullable', 'string', 'max:150'],
        ]);

        $firebaseUid = $this->authenticatedFirebaseUid($request);
        $tokenEmail = $request->attributes->get('firebase_email');
        $tokenEmail = is_string($tokenEmail) ? strtolower(trim($tokenEmail)) : '';

        $shortName = $validated['campus_short_name'] ?? 'Unimal';
        $angkatan = $validated['angkatan'] ?? '25';

        $existing = TalkieUser::where('firebase_uid', $firebaseUid)->first();

        if (! $existing) {
            if ($tokenEmail === '' || ! filter_var($tokenEmail, FILTER_VALIDATE_EMAIL)) {
                return response()->json([
                    'message' => 'Email pengguna tidak tersedia pada token Firebase.',
                ], 422);
            }

            $existing = TalkieUser::where('email', $tokenEmail)->first();
            if ($existing) {
                $boundUid = trim((string) $existing->firebase_uid);
                if ($boundUid !== '' && $boundUid !== $firebaseUid) {
                    return response()->json([
                        'message' => 'Email sudah terhubung dengan akun Firebase lain.',
                    ], 409);
                }
            }
        }

        if ($existing) {
            $existing->update([
                'firebase_uid' => $firebaseUid,
                'handle' => $existing->handle ?: ($validated['handle'] ?? null),
                'display_name' => $existing->display_name ?: ($validated['display_name'] ?? null),
                'bio' => $existing->bio ?: ($validated['bio'] ?? null),
                'avatar_url' => $existing->avatar_url ?: ($validated['avatar_url'] ?? null),
                'campus_short_name' => $validated['campus_short_name'] ?? $existing->campus_short_name,
                'campus_full_name' => $validated['campus_full_name'] ?? $existing->campus_full_name,
                'angkatan' => $validated['angkatan'] ?? $existing->angkatan,
                'nim_masked' => $validated['nim_masked'] ?? $existing->nim_masked,
                'role_label' => $validated['role_label'] ?? $existing->role_label,
                'last_seen_at' => now(),
            ]);
            $user = $existing->fresh();
        } else {
            $user = TalkieUser::create([
                'email' => $tokenEmail,
                'firebase_uid' => $firebaseUid,
                'handle' => $validated['handle'] ?? null,
                'display_name' => $validated['display_name'] ?? null,
                'bio' => $validated['bio'] ?? null,
                'avatar_url' => $validated['avatar_url'] ?? null,
                'campus_short_name' => $shortName,
                'campus_full_name' => $validated['campus_full_name'] ?? "Universitas {$shortName}",
                'angkatan' => $angkatan,
                'nim_masked' => $validated['nim_masked'] ?? "{$angkatan}0121***",
                'role_label' => $validated['role_label'] ?? "Mahasiswa {$shortName} '{$angkatan}",
                'last_seen_at' => now(),
            ]);
        }

        $email = strtolower((string) $user->email);
        $counts = $this->getFollowCounts($email);

        return response()->json([
            'status' => 'synced',
            'user' => array_merge($user->toArray(), $counts),
        ]);
    }

    public function updateUserProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'new_email' => ['nullable', 'email'],
            'display_name' => ['required', 'string', 'max:150'],
            'handle' => ['required', 'string', 'max:100'],
            'bio' => ['nullable', 'string', 'max:255'],
            'campus_short_name' => ['nullable', 'string', 'max:50'],
            'campus_full_name' => ['nullable', 'string', 'max:191'],
            'angkatan' => ['nullable', 'string', 'max:10'],
            'nim_masked' => ['nullable', 'string', 'max:30'],
            'role_label' => ['nullable', 'string', 'max:150'],
        ]);

        $email = strtolower(trim($validated['email']));
        $targetEmail = ! empty($validated['new_email'])
            ? strtolower(trim($validated['new_email']))
            : $email;

        if ($targetEmail !== $email && TalkieUser::where('email', $targetEmail)->exists()) {
            return response()->json(['message' => 'Email baru sudah digunakan akun lain.'], 422);
        }

        $rawHandle = ltrim(trim($validated['handle']), '@');
        $cleanHandle = $rawHandle !== '' ? '@' . $rawHandle : null;

        $user = TalkieUser::firstOrNew(['email' => $email]);
        if (! $user->exists) {
            $shortName = $validated['campus_short_name'] ?? 'Unimal';
            $angkatan = $validated['angkatan'] ?? '25';
            $user->campus_short_name = $shortName;
            $user->campus_full_name = $validated['campus_full_name'] ?? "Universitas {$shortName}";
            $user->angkatan = $angkatan;
            $user->nim_masked = $validated['nim_masked'] ?? "{$angkatan}0121***";
            $user->role_label = $validated['role_label'] ?? "Mahasiswa {$shortName} '{$angkatan}";
            $user->status = 'active';
        }

        $user->email = $targetEmail;
        $user->display_name = trim($validated['display_name']);
        $user->handle = $cleanHandle;
        $user->bio = isset($validated['bio']) ? trim($validated['bio']) : null;
        $user->last_seen_at = now();
        $user->save();

        // Sinkronkan nama publik pada postingan & komentar non-anonim milik user ini
        if ($user->display_name && $cleanHandle) {
            MenfessPost::where('user_email', $email)
                ->where('is_anonymous', false)
                ->update([
                    'user_email' => $targetEmail,
                    'author_name' => "Dikirim publik ({$cleanHandle})",
                ]);
            MenfessComment::where('user_email', $email)
                ->update([
                    'user_email' => $targetEmail,
                    'author_name' => $user->display_name,
                ]);
        }

        $counts = $this->getFollowCounts($targetEmail);

        return response()->json([
            'status' => 'updated',
            'user' => array_merge($user->fresh()->toArray(), $counts),
        ]);
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'avatar' => ['nullable', 'image', 'max:5120'],
            'avatar_base64' => ['nullable', 'string'],
            'extension' => ['nullable', 'string', 'max:10'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = TalkieUser::firstOrCreate(
            ['email' => $email],
            [
                'campus_short_name' => 'Unimal',
                'campus_full_name' => 'Universitas Malikussaleh',
                'angkatan' => '25',
                'nim_masked' => '250121***',
                'role_label' => "Mahasiswa Unimal '25",
                'status' => 'active',
                'last_seen_at' => now(),
            ]
        );

        $dir = public_path('uploads/avatars');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $avatarUrl = null;
        if ($request->hasFile('avatar')) {
            $file = $request->file('avatar');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $filename = 'avatar_' . $user->id . '_' . time() . '.' . $ext;
            $file->move($dir, $filename);
            $avatarUrl = '/api/avatars/' . $filename;
        } elseif (! empty($validated['avatar_base64'])) {
            $rawBase64 = $validated['avatar_base64'];
            $ext = strtolower($validated['extension'] ?? 'jpg');
            if (preg_match('/^data:image\/([a-zA-Z0-9]+);base64,/', $rawBase64, $matches)) {
                $ext = strtolower($matches[1]);
                $rawBase64 = substr($rawBase64, strpos($rawBase64, ',') + 1);
            }
            $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'jpg';
            if ($ext === 'jpeg') {
                $ext = 'jpg';
            }

            $binary = base64_decode($rawBase64, true);
            if ($binary === false || strlen($binary) === 0) {
                return response()->json(['message' => 'Format gambar tidak valid.'], 422);
            }

            $filename = 'avatar_' . $user->id . '_' . time() . '.' . $ext;
            file_put_contents($dir . DIRECTORY_SEPARATOR . $filename, $binary);
            $avatarUrl = '/api/avatars/' . $filename;
        } else {
            return response()->json(['message' => 'File foto profil wajib dikirim.'], 422);
        }

        // Hapus file avatar lama jika tersimpan lokal
        if ($user->avatar_url) {
            $oldFilename = basename($user->avatar_url);
            $oldPath = public_path('uploads/avatars/' . $oldFilename);
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $user->avatar_url = $avatarUrl;
        $user->last_seen_at = now();
        $user->save();

        $counts = $this->getFollowCounts($email);

        return response()->json([
            'status' => 'ok',
            'avatar_url' => $avatarUrl,
            'user' => array_merge($user->fresh()->toArray(), $counts),
        ]);
    }

    public function getMenfess(Request $request): JsonResponse
    {
        $viewerEmail = strtolower(trim((string) $request->query('viewer_email', '')));

        $posts = MenfessPost::where('status', 'published')
            ->with(['talkieUser', 'comments.replies'])
            ->orderByDesc('created_at')
            ->get();

        $avatarMap = $this->buildAvatarMapFromPosts($posts);

        return response()->json([
            'data' => $posts->map(
                fn (MenfessPost $post) => $this->formatPost($post, $viewerEmail, $avatarMap)
            )->values(),
        ]);
    }

    public function showMenfess(Request $request, string $id): JsonResponse
    {
        $viewerEmail = strtolower(trim((string) $request->query('viewer_email', '')));

        $post = MenfessPost::where('id', $id)
            ->where('status', 'published')
            ->with(['talkieUser', 'comments.replies'])
            ->first();

        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $avatarMap = $this->buildAvatarMapFromPosts(collect([$post]));

        return response()->json([
            'data' => $this->formatPost($post, $viewerEmail, $avatarMap),
        ]);
    }

    public function storeMenfess(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:100'],
            'user_email' => ['nullable', 'email'],
            'author_name' => ['required', 'string', 'max:150'],
            'author_handle' => ['required', 'string', 'max:191'],
            'time_ago' => ['nullable', 'string', 'max:50'],
            'target_title' => ['nullable', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'tag' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'base_type' => ['nullable', 'string', 'max:100'],
            'is_anonymous' => ['boolean'],
            'allow_comments' => ['boolean'],
            'is_user_post' => ['boolean'],
            'image_path' => ['nullable', 'string', 'max:255'],
            'video_path' => ['nullable', 'string', 'max:255'],
        ]);

        $userEmail = ! empty($validated['user_email'])
            ? strtolower(trim($validated['user_email']))
            : null;

        $talkieUserId = null;
        if ($userEmail !== null) {
            $user = TalkieUser::where('email', $userEmail)->first();
            $talkieUserId = $user?->id;
        }

        $postId = $validated['id'] ?? 'menfess_' . round(microtime(true) * 1000);

        $post = MenfessPost::updateOrCreate(
            ['id' => $postId],
            [
                'talkie_user_id' => $talkieUserId,
                'user_email' => $userEmail,
                'author_name' => $validated['author_name'],
                'author_handle' => $validated['author_handle'],
                'time_ago' => $validated['time_ago'] ?? 'Baru saja',
                'target_title' => $validated['target_title'] ?? null,
                'content' => $validated['content'],
                'tag' => $validated['tag'],
                'category' => $validated['category'] ?? 'Curhat',
                'base_type' => $validated['base_type'] ?? 'Base Talkie (-Ikie!)',
                'is_anonymous' => $validated['is_anonymous'] ?? true,
                'allow_comments' => $validated['allow_comments'] ?? true,
                'is_user_post' => $validated['is_user_post'] ?? true,
                'image_path' => $validated['image_path'] ?? null,
                'video_path' => $validated['video_path'] ?? null,
                'status' => 'published',
            ]
        );

        $post->load(['talkieUser', 'comments.replies']);
        $avatarMap = $this->buildAvatarMapFromPosts(collect([$post]));

        // Notifikasi untuk teman (saling follow) jika user membuat postingan baru
        if ($userEmail !== null && ! $post->is_anonymous) {
            $poster = TalkieUser::where('email', $userEmail)->first();
            $posterName = $poster?->display_name ?: explode('@', $userEmail)[0];
            $following = UserFollow::where('follower_email', $userEmail)->pluck('following_email')->all();
            $followers = UserFollow::where('following_email', $userEmail)->pluck('follower_email')->all();
            $friends = array_values(array_unique(array_intersect($following, $followers)));

            $fcm = app(FcmNotificationService::class);
            $preview = mb_strimwidth($post->content, 0, 80, '...');
            foreach ($friends as $friendEmail) {
                if (strtolower($friendEmail) === $userEmail) {
                    continue;
                }
                $fcm->notifyUser(
                    recipientEmail: $friendEmail,
                    actorEmail: $userEmail,
                    actorName: $posterName,
                    actorAvatarUrl: $poster?->avatar_url,
                    type: 'friend_post',
                    title: "{$posterName} memposting menfess baru",
                    body: $preview,
                    relatedPostId: $post->id,
                );
            }
        }

        return response()->json([
            'status' => 'created',
            'data' => $this->formatPost($post, $userEmail ?? '', $avatarMap),
        ], 201);
    }

    public function uploadMenfessImage(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'image.required' => 'File gambar wajib dikirim.',
            'image.uploaded' => 'File gambar gagal diunggah.',
            'image.file' => 'File gambar tidak valid.',
            'image.image' => 'File harus berupa gambar.',
            'image.mimes' => 'Format gambar harus JPEG, PNG, atau WebP.',
            'image.max' => 'Ukuran gambar maksimal 5 MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first('image'),
                'errors' => $validator->errors(),
            ], 422);
        }

        $file = $request->file('image');
        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };

        if ($extension === null) {
            return response()->json([
                'message' => 'Format gambar harus JPEG, PNG, atau WebP.',
            ], 422);
        }

        $path = 'menfess/' . Str::uuid()->toString() . '.' . $extension;
        $stream = fopen($file->getRealPath(), 'r');

        if ($stream === false) {
            return response()->json([
                'message' => 'File gambar tidak dapat dibaca.',
            ], 422);
        }

        try {
            $disk = Storage::disk('cloudinary');

            if (! $disk->put($path, $stream)) {
                throw new \RuntimeException('Gagal menyimpan gambar ke Cloudinary.');
            }

            $url = $disk->url($path);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Gagal mengunggah gambar ke Cloudinary.',
            ], 500);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $isCloudinaryHost = $host === 'res.cloudinary.com' || str_ends_with($host, '.cloudinary.com');

        if ($scheme !== 'https' || ! $isCloudinaryHost) {
            return response()->json([
                'message' => 'URL gambar Cloudinary tidak valid.',
            ], 500);
        }

        return response()->json([
            'status' => 'ok',
            'image_url' => $url,
        ]);
    }

    public function toggleLike(Request $request, string $id): JsonResponse
    {
        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $oldLikesCount = (int) $post->likes_count;
        $wasLiked = (bool) $post->is_liked;

        if ($request->has('is_liked') && $request->has('likes_count')) {
            $post->is_liked = (bool) $request->boolean('is_liked');
            $post->likes_count = max(0, (int) $request->integer('likes_count'));
        } else {
            $post->is_liked = ! $post->is_liked;
            $post->likes_count = $post->is_liked ? $post->likes_count + 1 : max(0, $post->likes_count - 1);
        }
        $post->save();

        $didLike = $request->has('is_liked')
            ? ($request->boolean('is_liked') && ($post->likes_count > $oldLikesCount || ! $wasLiked))
            : ($post->is_liked && ! $wasLiked);

        $likerEmail = strtolower(trim((string) $request->input('liker_email', '')));
        $ownerEmail = strtolower((string) ($post->user_email ?? ''));
        if ($didLike && $likerEmail !== '' && $ownerEmail !== '' && $likerEmail !== $ownerEmail) {
            $liker = TalkieUser::where('email', $likerEmail)->first();
            $likerName = $liker?->display_name ?: explode('@', $likerEmail)[0];
            $preview = mb_strimwidth($post->content, 0, 70, '...');
            $isConfess = strtolower((string) $post->category) === 'confess' || $post->is_anonymous;
            $likeTitle = $isConfess
                ? "{$likerName} menyukai postingan confess kamu"
                : "{$likerName} menyukai postinganmu";

            app(FcmNotificationService::class)->notifyUser(
                recipientEmail: $ownerEmail,
                actorEmail: $likerEmail,
                actorName: $likerName,
                actorAvatarUrl: $liker?->avatar_url,
                type: 'like',
                title: $likeTitle,
                body: "\"{$preview}\"",
                relatedPostId: $post->id,
            );
        }

        return response()->json(['status' => 'ok', 'likes_count' => $post->likes_count, 'is_liked' => $post->is_liked]);
    }

    public function toggleRepost(Request $request, string $id): JsonResponse
    {
        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        if ($request->has('is_reposted') && $request->has('repost_count')) {
            $post->is_reposted = (bool) $request->boolean('is_reposted');
            $post->repost_count = max(0, (int) $request->integer('repost_count'));
        } else {
            $post->is_reposted = ! $post->is_reposted;
            $post->repost_count = $post->is_reposted ? $post->repost_count + 1 : max(0, $post->repost_count - 1);
        }
        $post->save();

        return response()->json(['status' => 'ok', 'repost_count' => $post->repost_count, 'is_reposted' => $post->is_reposted]);
    }

    public function toggleSave(Request $request, string $id): JsonResponse
    {
        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $post->is_saved = $request->has('is_saved') ? (bool) $request->boolean('is_saved') : ! $post->is_saved;
        $post->save();

        return response()->json(['status' => 'ok', 'is_saved' => $post->is_saved]);
    }

    public function storeComment(Request $request, string $postId): JsonResponse
    {
        $post = MenfessPost::find($postId);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:100'],
            'parent_id' => ['nullable', 'string', 'max:100'],
            'user_email' => ['nullable', 'email'],
            'author_name' => ['required', 'string', 'max:150'],
            'time_ago' => ['nullable', 'string', 'max:50'],
            'text' => ['nullable', 'string'],
            'avatar_initials' => ['nullable', 'string', 'max:10'],
            'avatar_bg_color' => ['nullable', 'string', 'max:20'],
            'reply_to_user' => ['nullable', 'string', 'max:150'],
            'image_path' => ['nullable', 'string', 'max:255'],
        ]);

        $commentId = $validated['id'] ?? 'c_' . round(microtime(true) * 1000);
        $userEmail = ! empty($validated['user_email'])
            ? strtolower(trim($validated['user_email']))
            : null;

        $comment = MenfessComment::updateOrCreate(
            ['id' => $commentId],
            [
                'post_id' => $post->id,
                'parent_id' => $validated['parent_id'] ?? null,
                'user_email' => $userEmail,
                'author_name' => $validated['author_name'],
                'time_ago' => $validated['time_ago'] ?? 'Baru saja',
                'text' => $validated['text'] ?? '',
                'avatar_initials' => $validated['avatar_initials'] ?? 'TK',
                'avatar_bg_color' => $validated['avatar_bg_color'] ?? '#38BDF8',
                'reply_to_user' => $validated['reply_to_user'] ?? null,
                'image_path' => $validated['image_path'] ?? null,
            ]
        );

        $post->replies_count = $post->allComments()->count();
        $post->save();

        $avatarMap = [];
        if ($userEmail !== null) {
            $avatarMap[$userEmail] = TalkieUser::where('email', $userEmail)->value('avatar_url');
        }

        $ownerEmail = strtolower((string) ($post->user_email ?? ''));
        if ($userEmail !== null) {
            $commenter = TalkieUser::where('email', $userEmail)->first();
            $commenterName = $commenter?->display_name ?: $comment->author_name;
            $preview = mb_strimwidth((string) $comment->text, 0, 80, '...');
            $bodyText = $preview !== '' ? "\"{$preview}\"" : 'Mengirim foto pada komentar.';
            $fcm = app(FcmNotificationService::class);
            $notifiedParentEmail = null;

            // 1. Jika ini balasan komentar, kirim notifikasi ke pemilik komentar induk
            if (! empty($comment->parent_id)) {
                $parentComment = MenfessComment::find($comment->parent_id);
                $parentEmail = strtolower((string) ($parentComment?->user_email ?? ''));
                if ($parentEmail !== '' && $parentEmail !== $userEmail) {
                    $notifiedParentEmail = $parentEmail;
                    $fcm->notifyUser(
                        recipientEmail: $parentEmail,
                        actorEmail: $userEmail,
                        actorName: $commenterName,
                        actorAvatarUrl: $commenter?->avatar_url,
                        type: 'comment_reply',
                        title: "{$commenterName} membalas komentarmu",
                        body: $bodyText,
                        relatedPostId: $post->id,
                    );
                }
            }

            // 2. Kirim notifikasi ke pemilik postingan (jika berbeda dengan pengomentar & penerima reply)
            if ($ownerEmail !== '' && $ownerEmail !== $userEmail && $ownerEmail !== $notifiedParentEmail) {
                $fcm->notifyUser(
                    recipientEmail: $ownerEmail,
                    actorEmail: $userEmail,
                    actorName: $commenterName,
                    actorAvatarUrl: $commenter?->avatar_url,
                    type: 'comment',
                    title: ! empty($comment->parent_id)
                        ? "{$commenterName} membalas komentar di postinganmu"
                        : "{$commenterName} mengomentari menfess kamu",
                    body: $bodyText,
                    relatedPostId: $post->id,
                );
            }
        }

        return response()->json([
            'status' => 'created',
            'data' => $this->formatComment($comment, $avatarMap),
        ], 201);
    }

    public function toggleCommentLike(Request $request, string $commentId): JsonResponse
    {
        $comment = MenfessComment::find($commentId);
        if (! $comment) {
            return response()->json(['message' => 'Comment not found'], 404);
        }

        if ($request->has('is_liked') && $request->has('likes_count')) {
            $comment->is_liked = (bool) $request->boolean('is_liked');
            $comment->likes_count = max(0, (int) $request->integer('likes_count'));
        } else {
            $comment->is_liked = ! $comment->is_liked;
            $comment->likes_count = $comment->is_liked ? $comment->likes_count + 1 : max(0, $comment->likes_count - 1);
        }
        $comment->save();

        return response()->json(['status' => 'ok', 'likes_count' => $comment->likes_count, 'is_liked' => $comment->is_liked]);
    }

    public function getChats(Request $request): JsonResponse
    {
        $viewerEmail = strtolower(trim((string) $request->query('viewer_email', '')));

        $query = ChatRoom::with('messages')->orderByDesc('updated_at');

        if ($viewerEmail !== '') {
            $query->where(function ($q) use ($viewerEmail) {
                $q->whereNull('recipient_email')
                    ->orWhere('recipient_email', '')
                    ->orWhere('creator_email', $viewerEmail)
                    ->orWhere('recipient_email', $viewerEmail);
            });
        }

        $rooms = $query->get();
        $peerMap = $this->buildChatPeerUserMap($rooms, $viewerEmail);
        $friendSet = $this->buildFriendEmailSet($viewerEmail);

        return response()->json([
            'data' => $rooms->map(
                fn (ChatRoom $room) => $this->formatChatRoom($room, $viewerEmail, $peerMap, $friendSet)
            )->values(),
        ]);
    }

    public function showChat(Request $request, string $chatId): JsonResponse
    {
        $viewerEmail = strtolower(trim((string) $request->query('viewer_email', '')));
        $room = ChatRoom::with('messages')->find($chatId);
        if (! $room) {
            return response()->json(['message' => 'Chat room not found'], 404);
        }

        $peerMap = $this->buildChatPeerUserMap(collect([$room]), $viewerEmail);
        $friendSet = $this->buildFriendEmailSet($viewerEmail);

        return response()->json([
            'data' => $this->formatChatRoom($room, $viewerEmail, $peerMap, $friendSet),
        ]);
    }

    public function greetUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sender_email' => ['required', 'email'],
            'recipient_email' => ['required', 'email'],
            'message' => ['nullable', 'string', 'max:500'],
            'send_greeting' => ['nullable', 'boolean'],
        ]);

        $senderEmail = strtolower(trim($validated['sender_email']));
        $recipientEmail = strtolower(trim($validated['recipient_email']));

        if ($senderEmail === $recipientEmail) {
            return response()->json(['message' => 'Tidak bisa menyapa akun sendiri.'], 422);
        }

        $recipient = TalkieUser::where('email', $recipientEmail)->first();
        if (! $recipient) {
            return response()->json(['message' => 'Akun tujuan tidak ditemukan.'], 404);
        }

        $displayName = $recipient->display_name ?: explode('@', $recipient->email)[0];
        $avatarText = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $displayName) ?: 'TK', 0, 2));

        $room = ChatRoom::where(function ($q) use ($senderEmail, $recipientEmail) {
            $q->where('creator_email', $senderEmail)->where('recipient_email', $recipientEmail);
        })->orWhere(function ($q) use ($senderEmail, $recipientEmail) {
            $q->where('creator_email', $recipientEmail)->where('recipient_email', $senderEmail);
        })->orWhere(function ($q) use ($senderEmail, $displayName) {
            $q->where('creator_email', $senderEmail)
                ->where(function ($sub) {
                    $sub->whereNull('recipient_email')->orWhere('recipient_email', '');
                })
                ->whereRaw('LOWER(name) = ?', [strtolower($displayName)]);
        })->first();

        if ($room && empty($room->recipient_email)) {
            $room->recipient_email = $recipientEmail;
            $room->save();
        }
        $timeStr = now()->format('H:i');

        $shouldSendGreeting = $request->boolean('send_greeting', true);
        $isFriend = UserFollow::where('follower_email', $senderEmail)
            ->where('following_email', $recipientEmail)
            ->exists()
            && UserFollow::where('follower_email', $recipientEmail)
                ->where('following_email', $senderEmail)
                ->exists();
        $greetingText = trim((string) ($validated['message'] ?? ''));
        if ($greetingText === '' && $shouldSendGreeting) {
            $greetingText = '👋 Hai! Salam kenal dari Talkie!';
        }

        if (! $room) {
            $room = ChatRoom::create([
                'id' => 'chat_' . round(microtime(true) * 1000),
                'creator_email' => $senderEmail,
                'recipient_email' => $recipientEmail,
                'name' => $displayName,
                'tag' => $isFriend ? 'Teman' : $recipient->campus_short_name,
                'tag_color' => $isFriend ? '#10B981' : '#38BDF8',
                'avatar_text' => $avatarText,
                'avatar_color' => $isFriend ? '#0F766E' : '#1E3A8A',
                'status' => $isFriend
                    ? "Teman • {$recipient->role_label}"
                    : $recipient->role_label,
                'has_megaphone' => false,
                'has_online_dot' => true,
                'is_anonim' => false,
                'is_teman' => $isFriend,
                'unread_count' => $greetingText !== '' ? 1 : 0,
                'last_message' => $greetingText !== '' ? $greetingText : 'Mulai obrolan dengan sapaan!',
                'last_time' => $timeStr,
            ]);
        }

        if ($greetingText !== '') {
            ChatMessage::create([
                'id' => 'msg_' . round(microtime(true) * 1000),
                'chat_room_id' => $room->id,
                'sender_email' => $senderEmail,
                'is_me' => true,
                'text' => $greetingText,
                'time' => $timeStr,
                'type' => 'text',
            ]);
            $room->last_message = $greetingText;
            $room->last_time = $timeStr;
            $room->unread_count = $room->unread_count + 1;
            $room->touch();
            $room->save();

            $sender = TalkieUser::where('email', $senderEmail)->first();
            $senderName = $sender?->display_name ?: explode('@', $senderEmail)[0];
            app(FcmNotificationService::class)->notifyUser(
                recipientEmail: $recipientEmail,
                actorEmail: $senderEmail,
                actorName: $senderName,
                actorAvatarUrl: $sender?->avatar_url,
                type: 'message',
                title: "Pesan baru dari {$senderName}",
                body: $greetingText,
                relatedChatId: $room->id,
            );
        }

        $room->load('messages');
        $peerMap = $this->buildChatPeerUserMap(collect([$room]), $senderEmail);
        $friendSet = $this->buildFriendEmailSet($senderEmail);

        return response()->json([
            'status' => 'ok',
            'data' => $this->formatChatRoom($room, $senderEmail, $peerMap, $friendSet),
        ]);
    }

    public function storeChat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:100'],
            'creator_email' => ['nullable', 'email'],
            'recipient_email' => ['nullable', 'email'],
            'sender_email' => ['nullable', 'email'],
            'name' => ['required', 'string', 'max:150'],
            'tag' => ['nullable', 'string', 'max:50'],
            'tag_color' => ['nullable', 'string', 'max:20'],
            'avatar_text' => ['nullable', 'string', 'max:10'],
            'avatar_color' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'string', 'max:150'],
            'has_megaphone' => ['boolean'],
            'has_online_dot' => ['boolean'],
            'is_anonim' => ['boolean'],
            'is_teman' => ['boolean'],
            'initial_message' => ['required', 'string'],
            'initial_message_id' => ['nullable', 'string', 'max:100'],
            'last_time' => ['nullable', 'string', 'max:20'],
        ]);

        $roomId = $validated['id'] ?? 'chat_' . round(microtime(true) * 1000);
        $timeStr = $validated['last_time'] ?? now()->format('H:i');

        $creatorEmail = ! empty($validated['creator_email'])
            ? strtolower(trim($validated['creator_email']))
            : null;
        $recipientEmail = ! empty($validated['recipient_email'])
            ? strtolower(trim($validated['recipient_email']))
            : null;
        $senderEmail = ! empty($validated['sender_email'])
            ? strtolower(trim($validated['sender_email']))
            : $creatorEmail;

        // Jika recipient_email belum diisi, cocokkan nama/handle ke akun TalkieUser yang ada
        $trimmedName = trim($validated['name']);
        if (! $recipientEmail && $trimmedName !== '') {
            $cleanHandle = '@' . ltrim($trimmedName, '@');
            $matchedUser = TalkieUser::whereRaw('LOWER(display_name) = ?', [strtolower($trimmedName)])
                ->orWhereRaw('LOWER(handle) = ?', [strtolower($cleanHandle)])
                ->first();
            if ($matchedUser && strtolower($matchedUser->email) !== $creatorEmail) {
                $recipientEmail = strtolower($matchedUser->email);
            }
        }

        // Cari ruang obrolan yang sudah ada agar history chat lama tetap terjaga
        $existingDirect = null;
        if ($creatorEmail && $recipientEmail) {
            $existingDirect = ChatRoom::where(function ($q) use ($creatorEmail, $recipientEmail) {
                $q->where('creator_email', $creatorEmail)->where('recipient_email', $recipientEmail);
            })->orWhere(function ($q) use ($creatorEmail, $recipientEmail) {
                $q->where('creator_email', $recipientEmail)->where('recipient_email', $creatorEmail);
            })->first();
        }

        if (! $existingDirect && $creatorEmail && $trimmedName !== '') {
            $existingDirect = ChatRoom::where(function ($q) use ($creatorEmail, $trimmedName) {
                $q->where('creator_email', $creatorEmail)
                    ->whereRaw('LOWER(name) = ?', [strtolower($trimmedName)]);
            })->orWhere(function ($q) use ($creatorEmail, $trimmedName) {
                $q->where('recipient_email', $creatorEmail)
                    ->whereRaw('LOWER(name) = ?', [strtolower($trimmedName)]);
            })->first();
        }

        if ($existingDirect) {
            $room = $existingDirect;
            if (empty($room->recipient_email) && $recipientEmail) {
                $room->recipient_email = $recipientEmail;
            }
            $room->last_message = $validated['initial_message'];
            $room->last_time = $timeStr;
            $room->touch();
            $room->save();
        } else {
            $room = ChatRoom::updateOrCreate(
                ['id' => $roomId],
                [
                    'creator_email' => $creatorEmail,
                    'recipient_email' => $recipientEmail,
                    'name' => $trimmedName,
                    'tag' => $validated['tag'] ?? 'Curhat',
                    'tag_color' => $validated['tag_color'] ?? '#38BDF8',
                    'avatar_text' => $validated['avatar_text'] ?? 'AN',
                    'avatar_color' => $validated['avatar_color'] ?? '#1E3A8A',
                    'status' => $validated['status'] ?? 'Aktif baru saja • Enkripsi Anonim',
                    'has_megaphone' => $validated['has_megaphone'] ?? true,
                    'has_online_dot' => $validated['has_online_dot'] ?? true,
                    'is_anonim' => $validated['is_anonim'] ?? true,
                    'is_teman' => $validated['is_teman'] ?? false,
                    'unread_count' => 0,
                    'last_message' => $validated['initial_message'],
                    'last_time' => $timeStr,
                ]
            );
        }

        $msgId = $validated['initial_message_id'] ?? 'msg_' . round(microtime(true) * 1000);
        ChatMessage::updateOrCreate(
            ['id' => $msgId],
            [
                'chat_room_id' => $room->id,
                'sender_email' => $senderEmail,
                'is_me' => true,
                'text' => $validated['initial_message'],
                'time' => $timeStr,
                'type' => 'text',
            ]
        );

        if ($senderEmail && $room->recipient_email && strtolower($room->recipient_email) !== $senderEmail) {
            $sender = TalkieUser::where('email', $senderEmail)->first();
            $senderName = $room->is_anonim
                ? 'Pesan Anonim'
                : ($sender?->display_name ?: explode('@', $senderEmail)[0]);
            app(FcmNotificationService::class)->notifyUser(
                recipientEmail: strtolower($room->recipient_email),
                actorEmail: $senderEmail,
                actorName: $senderName,
                actorAvatarUrl: $room->is_anonim ? null : $sender?->avatar_url,
                type: 'message',
                title: "Pesan baru dari {$senderName}",
                body: mb_strimwidth($validated['initial_message'], 0, 100, '...'),
                relatedChatId: $room->id,
            );
        }

        $room->load('messages');
        $viewer = $creatorEmail ?? '';
        $peerMap = $this->buildChatPeerUserMap(collect([$room]), $viewer);
        $friendSet = $this->buildFriendEmailSet($viewer);

        return response()->json([
            'status' => $existingDirect ? 'reused' : 'created',
            'id' => $room->id,
            'data' => $this->formatChatRoom($room, $viewer, $peerMap, $friendSet),
        ], $existingDirect ? 200 : 201);
    }

    public function storeChatMessage(Request $request, string $chatId): JsonResponse
    {
        $room = ChatRoom::find($chatId);
        if (! $room) {
            return response()->json(['message' => 'Chat room not found'], 404);
        }

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:100'],
            'sender_email' => ['nullable', 'email'],
            'is_me' => ['boolean'],
            'text' => ['nullable', 'string'],
            'time' => ['nullable', 'string', 'max:20'],
            'type' => ['nullable', 'string', 'max:20'],
            'media_path' => ['nullable', 'string', 'max:255'],
            'file_name' => ['nullable', 'string', 'max:191'],
            'file_size' => ['nullable', 'string', 'max:50'],
            'duration' => ['nullable', 'string', 'max:50'],
            'last_message' => ['nullable', 'string'],
        ]);

        $msgId = $validated['id'] ?? 'msg_' . round(microtime(true) * 1000);
        $timeStr = $validated['time'] ?? now()->format('H:i');
        $senderEmail = ! empty($validated['sender_email'])
            ? strtolower(trim($validated['sender_email']))
            : null;

        $msg = ChatMessage::updateOrCreate(
            ['id' => $msgId],
            [
                'chat_room_id' => $room->id,
                'sender_email' => $senderEmail,
                'is_me' => $validated['is_me'] ?? true,
                'text' => $validated['text'] ?? '',
                'time' => $timeStr,
                'type' => $validated['type'] ?? 'text',
                'media_path' => $validated['media_path'] ?? null,
                'file_name' => $validated['file_name'] ?? null,
                'file_size' => $validated['file_size'] ?? null,
                'duration' => $validated['duration'] ?? null,
            ]
        );

        $room->last_message = $validated['last_message'] ?? ($validated['text'] ?: 'Pesan baru');
        $room->last_time = $timeStr;
        $room->touch();
        $room->save();

        if ($senderEmail) {
            $creator = strtolower((string) ($room->creator_email ?? ''));
            $recipient = strtolower((string) ($room->recipient_email ?? ''));
            $targetEmail = null;
            if ($creator === $senderEmail && $recipient !== '') {
                $targetEmail = $recipient;
            } elseif ($recipient === $senderEmail && $creator !== '') {
                $targetEmail = $creator;
            } elseif ($recipient !== '' && $recipient !== $senderEmail) {
                $targetEmail = $recipient;
            } elseif ($creator !== '' && $creator !== $senderEmail) {
                $targetEmail = $creator;
            }

            if ($targetEmail !== null) {
                $sender = TalkieUser::where('email', $senderEmail)->first();
                $senderName = $room->is_anonim
                    ? 'Pesan Anonim'
                    : ($sender?->display_name ?: explode('@', $senderEmail)[0]);
                $preview = $validated['last_message'] ?? ($validated['text'] ?: 'Mengirim lampiran baru');
                app(FcmNotificationService::class)->notifyUser(
                    recipientEmail: $targetEmail,
                    actorEmail: $senderEmail,
                    actorName: $senderName,
                    actorAvatarUrl: $room->is_anonim ? null : $sender?->avatar_url,
                    type: 'message',
                    title: "Pesan baru dari {$senderName}",
                    body: mb_strimwidth((string) $preview, 0, 100, '...'),
                    relatedChatId: $room->id,
                );
            }
        }

        return response()->json(['status' => 'created', 'id' => $msg->id], 201);
    }

    public function markChatAsRead(string $chatId): JsonResponse
    {
        $room = ChatRoom::find($chatId);
        if (! $room) {
            return response()->json(['message' => 'Chat room not found'], 404);
        }
        $room->unread_count = 0;
        $room->save();

        return response()->json(['status' => 'ok']);
    }

    public function registerFcmToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fcm_token' => ['required', 'string', 'max:512'],
            'platform' => ['nullable', 'string', 'max:30'],
        ]);

        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $token = trim($validated['fcm_token']);
        $platform = $validated['platform'] ?? 'unknown';

        DB::transaction(function () use ($user, $token, $platform) {
            TalkieUser::where('fcm_token', $token)
                ->whereKeyNot($user->getKey())
                ->update([
                    'fcm_token' => null,
                    'fcm_platform' => null,
                ]);

            $user->update([
                'fcm_token' => $token,
                'fcm_platform' => $platform,
                'last_seen_at' => now(),
            ]);
        });

        return response()->json(['status' => 'ok']);
    }

    public function releaseFcmToken(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        if ($user->fcm_token !== null || $user->fcm_platform !== null) {
            $user->update([
                'fcm_token' => null,
                'fcm_platform' => null,
            ]);
        }

        return response()->json(['status' => 'ok']);
    }

    public function getNotifications(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $userEmail = strtolower(trim((string) $user->email));

        $items = UserNotification::where('recipient_email', $userEmail)
            ->orderByDesc('created_at')
            ->limit(60)
            ->get()
            ->map(fn (UserNotification $n) => [
                'id' => $n->id,
                'recipient_email' => $n->recipient_email,
                'actor_email' => $n->actor_email,
                'actor_name' => $n->actor_name,
                'actor_avatar_url' => $n->actor_avatar_url,
                'type' => $n->type,
                'title' => $n->title,
                'body' => $n->body,
                'related_post_id' => $n->related_post_id,
                'related_chat_id' => $n->related_chat_id,
                'is_read' => $n->is_read,
                'created_at' => $n->created_at?->toIso8601String(),
                'time_ago' => $n->created_at ? $n->created_at->diffForHumans() : 'Baru saja',
            ]);

        $unreadCount = UserNotification::where('recipient_email', $userEmail)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'data' => $items,
            'unread_count' => $unreadCount,
        ]);
    }

    public function markNotificationRead(Request $request, int $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $userEmail = strtolower(trim((string) $user->email));
        $notif = UserNotification::where('id', $id)
            ->where('recipient_email', $userEmail)
            ->first();

        if (! $notif) {
            return response()->json(['message' => 'Notification not found'], 404);
        }

        $notif->is_read = true;
        $notif->save();

        return response()->json(['status' => 'ok']);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $userEmail = strtolower(trim((string) $user->email));
        UserNotification::where('recipient_email', $userEmail)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['status' => 'ok']);
    }

    private function authenticatedFirebaseUid(Request $request): string
    {
        return trim((string) $request->attributes->get('firebase_uid', ''));
    }

    private function authenticatedUser(Request $request): ?TalkieUser
    {
        $uid = $this->authenticatedFirebaseUid($request);
        if ($uid === '') {
            return null;
        }

        return TalkieUser::where('firebase_uid', $uid)->first();
    }

    private function resolveFollowStatus(bool $isFollowing, bool $isFollower): string
    {
        if ($isFollowing && $isFollower) {
            return 'friends';
        }
        if ($isFollowing) {
            return 'following';
        }
        if ($isFollower) {
            return 'follow_back';
        }
        return 'none';
    }

    private function getFollowCounts(string $email): array
    {
        $followingEmails = UserFollow::where('follower_email', $email)->pluck('following_email')->all();
        $followerEmails = UserFollow::where('following_email', $email)->pluck('follower_email')->all();
        $friendsCount = count(array_intersect($followingEmails, $followerEmails));

        return [
            'following_count' => count($followingEmails),
            'followers_count' => count($followerEmails),
            'friends_count' => $friendsCount,
        ];
    }

    private function formatUserSummary(TalkieUser $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'handle' => $user->handle,
            'display_name' => $user->display_name,
            'bio' => $user->bio,
            'avatar_url' => $user->avatar_url,
            'campus_short_name' => $user->campus_short_name,
            'campus_full_name' => $user->campus_full_name,
            'angkatan' => $user->angkatan,
            'role_label' => $user->role_label,
        ];
    }

    private function buildAvatarMapFromPosts($posts): array
    {
        $emails = [];
        foreach ($posts as $post) {
            if ($post->user_email) {
                $emails[] = strtolower($post->user_email);
            }
            if ($post->relationLoaded('comments')) {
                foreach ($post->comments as $comment) {
                    if ($comment->user_email) {
                        $emails[] = strtolower($comment->user_email);
                    }
                    if ($comment->relationLoaded('replies')) {
                        foreach ($comment->replies as $reply) {
                            if ($reply->user_email) {
                                $emails[] = strtolower($reply->user_email);
                            }
                        }
                    }
                }
            }
        }

        $emails = array_values(array_unique($emails));
        if (empty($emails)) {
            return [];
        }

        return TalkieUser::whereIn('email', $emails)
            ->pluck('avatar_url', 'email')
            ->mapWithKeys(fn ($url, $email) => [strtolower((string) $email) => $url])
            ->all();
    }

    private function buildChatPeerUserMap($rooms, string $viewerEmail): array
    {
        if ($viewerEmail === '') {
            return [];
        }

        $peerEmails = [];
        foreach ($rooms as $room) {
            $creator = strtolower((string) ($room->creator_email ?? ''));
            $recipient = strtolower((string) ($room->recipient_email ?? ''));
            if ($creator !== '' && $creator !== $viewerEmail) {
                $peerEmails[] = $creator;
            }
            if ($recipient !== '' && $recipient !== $viewerEmail) {
                $peerEmails[] = $recipient;
            }
        }

        $peerEmails = array_values(array_unique($peerEmails));
        if (empty($peerEmails)) {
            return [];
        }

        return TalkieUser::whereIn('email', $peerEmails)
            ->get()
            ->keyBy(fn (TalkieUser $u) => strtolower($u->email))
            ->all();
    }

    private function buildFriendEmailSet(string $viewerEmail): array
    {
        if ($viewerEmail === '') {
            return [];
        }
        $following = UserFollow::where('follower_email', $viewerEmail)->pluck('following_email')->all();
        $followers = UserFollow::where('following_email', $viewerEmail)->pluck('follower_email')->all();

        return array_flip(array_intersect($following, $followers));
    }

    private function formatPost(MenfessPost $post, string $viewerEmail = '', array $avatarMap = []): array
    {
        $ownerEmail = strtolower((string) ($post->user_email ?: $post->talkieUser?->email ?: ''));
        $isUserPost = $viewerEmail !== ''
            ? ($ownerEmail !== '' && $ownerEmail === $viewerEmail)
            : $post->is_user_post;

        $authorAvatarUrl = null;
        if (! $post->is_anonymous && $ownerEmail !== '') {
            $authorAvatarUrl = $avatarMap[$ownerEmail] ?? $post->talkieUser?->avatar_url;
        }

        return [
            'id' => $post->id,
            'user_email' => $ownerEmail !== '' ? $ownerEmail : null,
            'author_name' => $post->author_name,
            'author_handle' => $post->author_handle,
            'author_avatar_url' => $authorAvatarUrl,
            'time_ago' => $post->time_ago,
            'target_title' => $post->target_title,
            'content' => $post->content,
            'tag' => $post->tag,
            'category' => $post->category,
            'base_type' => $post->base_type,
            'is_anonymous' => $post->is_anonymous,
            'allow_comments' => $post->allow_comments,
            'likes_count' => $post->likes_count,
            'is_liked' => $post->is_liked,
            'replies_count' => $post->replies_count,
            'repost_count' => $post->repost_count,
            'is_reposted' => $post->is_reposted,
            'is_saved' => $post->is_saved,
            'is_user_post' => $isUserPost,
            'image_path' => $post->image_path,
            'video_path' => $post->video_path,
            'music_title' => $post->music_title,
            'liked_by_text' => $post->liked_by_text,
            'hashtag' => $post->hashtag,
            'comments' => $post->comments->map(fn (MenfessComment $c) => $this->formatComment($c, $avatarMap))->values(),
        ];
    }

    private function formatComment(MenfessComment $comment, array $avatarMap = []): array
    {
        $email = strtolower((string) ($comment->user_email ?? ''));
        $avatarUrl = $email !== '' ? ($avatarMap[$email] ?? null) : null;

        return [
            'id' => $comment->id,
            'user_email' => $comment->user_email,
            'author_name' => $comment->author_name,
            'avatar_url' => $avatarUrl,
            'time_ago' => $comment->time_ago,
            'text' => $comment->text,
            'likes_count' => $comment->likes_count,
            'is_liked' => $comment->is_liked,
            'avatar_initials' => $comment->avatar_initials,
            'avatar_bg_color' => $comment->avatar_bg_color,
            'reply_to_user' => $comment->reply_to_user,
            'image_path' => $comment->image_path,
            'replies' => $comment->relationLoaded('replies')
                ? $comment->replies->map(fn (MenfessComment $r) => $this->formatComment($r, $avatarMap))->values()
                : [],
        ];
    }

    private function formatChatRoom(
        ChatRoom $room,
        string $viewerEmail = '',
        array $peerMap = [],
        array $friendSet = []
    ): array {
        $lastMessage = $room->messages->last();
        $hasForeignUnread = $viewerEmail !== ''
            && $lastMessage !== null
            && strtolower((string) ($lastMessage->sender_email ?? '')) !== $viewerEmail;

        $creator = strtolower((string) ($room->creator_email ?? ''));
        $recipient = strtolower((string) ($room->recipient_email ?? ''));
        $peerEmail = null;
        if ($viewerEmail !== '') {
            if ($creator === $viewerEmail && $recipient !== '') {
                $peerEmail = $recipient;
            } elseif ($recipient === $viewerEmail && $creator !== '') {
                $peerEmail = $creator;
            } elseif ($creator !== '' && $creator !== $viewerEmail) {
                $peerEmail = $creator;
            }
        }

        /** @var TalkieUser|null $peerUser */
        $peerUser = $peerEmail ? ($peerMap[$peerEmail] ?? null) : null;
        $displayName = $room->name;
        $avatarUrl = null;
        $avatarText = $room->avatar_text;
        $isTeman = $room->is_teman;
        $tag = $room->tag;

        if ($peerUser) {
            if (! $room->is_anonim) {
                $displayName = $peerUser->display_name ?: explode('@', $peerUser->email)[0];
                $avatarText = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $displayName) ?: 'TK', 0, 2));
                $avatarUrl = $peerUser->avatar_url;
            }
            if (isset($friendSet[$peerEmail])) {
                $isTeman = true;
                if ($room->tag === $peerUser->campus_short_name || $room->tag === 'Teman') {
                    $tag = 'Teman';
                }
            }
        }

        return [
            'id' => $room->id,
            'creator_email' => $room->creator_email,
            'recipient_email' => $room->recipient_email,
            'peer_email' => $peerEmail,
            'name' => $displayName,
            'tag' => $tag,
            'tag_color' => $room->tag_color,
            'avatar_text' => $avatarText,
            'avatar_url' => $avatarUrl,
            'avatar_color' => $room->avatar_color,
            'status' => $room->status,
            'has_megaphone' => $room->has_megaphone,
            'has_online_dot' => $room->has_online_dot,
            'is_anonim' => $room->is_anonim,
            'is_teman' => $isTeman,
            'unread_count' => $hasForeignUnread ? max(1, $room->unread_count) : $room->unread_count,
            'last_message' => $room->last_message,
            'last_time' => $room->last_time,
            'messages' => $room->messages->map(function (ChatMessage $m) use ($viewerEmail) {
                $isMe = $m->is_me;
                if ($viewerEmail !== '') {
                    $sender = strtolower((string) ($m->sender_email ?? ''));
                    $isMe = $sender !== '' && $sender === $viewerEmail;
                }

                return [
                    'id' => $m->id,
                    'sender_email' => $m->sender_email,
                    'is_me' => $isMe,
                    'text' => $m->text,
                    'time' => $m->time,
                    'type' => $m->type,
                    'media_path' => $m->media_path,
                    'file_name' => $m->file_name,
                    'file_size' => $m->file_size,
                    'duration' => $m->duration,
                ];
            })->values(),
        ];
    }
}
