<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatPollVote;
use App\Models\ChatRoom;
use App\Models\MenfessComment;
use App\Models\MenfessCommentLike;
use App\Models\MenfessPost;
use App\Models\MenfessPostLike;
use App\Models\MenfessPostSave;
use App\Models\MenfessRepost;
use App\Models\TalkieUser;
use App\Models\UserFollow;
use App\Models\UserNotification;
use App\Services\FcmNotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TalkieApiController extends Controller
{
    /** @var array<string, array<string, bool>> */
    private array $friendSetCache = [];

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
        if ($safe === '' || $safe !== $filename || str_contains($safe, '..')) {
            return response()->json(['message' => 'Avatar not found'], 404);
        }

        $path = storage_path('app/avatars/' . $safe);
        if (! is_file($path)) {
            $path = public_path('uploads/avatars/' . $safe);
        }
        if (! is_file($path)) {
            return response()->json(['message' => 'Avatar not found'], 404);
        }

        $mime = $this->detectAvatarMime((string) file_get_contents($path));
        if ($mime === null) {
            return response()->json(['message' => 'Avatar not found'], 404);
        }

        return response()->file($path, [
            'Cache-Control' => 'public, max-age=86400',
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="' . $safe . '"',
        ]);
    }

    public function getUsers(Request $request): JsonResponse
    {
        $viewerEmail = $this->resolveViewerEmail($request);
        $search = strtolower(trim((string) $request->query('search', '')));

        $excludeEmails = [];
        $requestExcludes = $request->query('exclude_email');
        if (is_string($requestExcludes)) {
            foreach (explode(',', $requestExcludes) as $excluded) {
                $normalized = strtolower(trim($excluded));
                if ($normalized !== '') {
                    $excludeEmails[] = $normalized;
                }
            }
        }

        $query = TalkieUser::where('status', 'active')->orderByDesc('last_seen_at');
        if ($excludeEmails !== []) {
            $query->whereNotIn('email', array_values(array_unique($excludeEmails)));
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
        $viewerEmail = $this->resolveViewerEmail($request);
        $viewerUid = $this->authenticatedFirebaseUid($request);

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

        $posts = MenfessPost::where('status', 'published')
            ->where('user_email', $targetEmail)
            ->where('is_anonymous', false)
            ->with(['talkieUser', 'comments.replies', 'reposts'])
            ->orderByDesc('created_at')
            ->get();

        $friendSet = $this->friendSetFor($viewerEmail);
        $repostRows = MenfessRepost::where('user_email', $targetEmail)
            ->whereHas('post', fn ($q) => $q->where('status', 'published'))
            ->with(['post.talkieUser', 'post.comments.replies', 'post.reposts'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();
        $repostedPosts = $repostRows
            ->filter(fn (MenfessRepost $row) => $this->isRepostVisible($row, $viewerEmail, $friendSet))
            ->map(fn (MenfessRepost $row) => $row->post)
            ->filter()
            ->unique('id')
            ->values();

        $avatarMap = $this->buildAvatarMapFromPosts($posts->concat($repostedPosts));
        $authorNameMap = $this->buildAuthorNameMapFromPosts($posts->concat($repostedPosts));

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
                fn (MenfessPost $p) => $this->formatPost($p, $viewerEmail, $avatarMap, $viewerUid, $authorNameMap)
            )->values(),
            'reposted_posts' => $repostedPosts->map(
                fn (MenfessPost $p) => $this->formatPost($p, $viewerEmail, $avatarMap, $viewerUid, $authorNameMap)
            )->values(),
        ]);
    }

    public function toggleFollow(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $validated = $request->validate([
            'follower_email' => ['nullable', 'email'],
            'target_email' => ['required', 'email'],
            'action' => ['nullable', 'in:follow,unfollow,toggle'],
        ]);

        $followerEmail = strtolower(trim((string) $user->email));
        $targetEmail = strtolower(trim($validated['target_email']));
        $action = $validated['action'] ?? 'toggle';

        if (isset($validated['follower_email'])
            && strtolower(trim($validated['follower_email'])) !== $followerEmail) {
            return response()->json(['message' => 'Tidak boleh mengubah relasi akun lain.'], 403);
        }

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

        $this->friendSetCache = [];

        $isFollower = UserFollow::where('follower_email', $targetEmail)
            ->where('following_email', $followerEmail)
            ->exists();
        $isFriend = $isFollowing && $isFollower;
        $targetCounts = $this->getFollowCounts($targetEmail);
        $viewerCounts = $this->getFollowCounts($followerEmail);

        if ($isFollowing) {
            $actor = $user;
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
        $authUser = $this->authenticatedUser($request);
        if (! $authUser) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $validated = $request->validate([
            'email' => ['nullable', 'email'],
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

        $authEmail = strtolower(trim((string) $authUser->email));
        $email = isset($validated['email']) ? strtolower(trim($validated['email'])) : $authEmail;
        if ($email !== $authEmail) {
            return response()->json(['message' => 'Tidak boleh mengubah profil akun lain.'], 403);
        }

        if (! empty($validated['new_email'])
            && strtolower(trim((string) $validated['new_email'])) !== $authEmail) {
            return response()->json([
                'message' => 'Email akun tidak dapat diubah. Perubahan email harus melalui Firebase Authentication.',
            ], 422);
        }

        $rawHandle = ltrim(trim($validated['handle']), '@');
        $cleanHandle = $rawHandle !== '' ? '@' . $rawHandle : null;

        $user = $authUser;
        $user->display_name = trim($validated['display_name']);
        $user->handle = $cleanHandle;
        $user->bio = isset($validated['bio']) ? trim($validated['bio']) : null;
        $user->last_seen_at = now();

        DB::transaction(function () use ($user, $authEmail, $cleanHandle) {
            $user->save();

            if ($user->display_name && $cleanHandle) {
                MenfessPost::where('user_email', $authEmail)
                    ->where('is_anonymous', false)
                    ->update([
                        'author_name' => $this->publicAuthorLabel($user->display_name, $user->handle, $user->display_name),
                    ]);
                MenfessComment::where('user_email', $authEmail)
                    ->update([
                        'author_name' => $user->display_name,
                    ]);
            }
        });

        $this->friendSetCache = [];
        $counts = $this->getFollowCounts($authEmail);

        return response()->json([
            'status' => 'updated',
            'user' => array_merge($user->fresh()->toArray(), $counts),
        ]);
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $authUser = $this->authenticatedUser($request);
        if (! $authUser) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $validated = $request->validate([
            'email' => ['nullable', 'email'],
            'avatar' => ['nullable', 'file'],
            'avatar_base64' => ['nullable', 'string'],
            'extension' => ['nullable', 'string', 'max:10'],
        ]);

        $authEmail = strtolower(trim((string) $authUser->email));
        $email = isset($validated['email']) ? strtolower(trim($validated['email'])) : $authEmail;
        if ($email !== $authEmail) {
            return response()->json(['message' => 'Tidak boleh mengubah avatar akun lain.'], 403);
        }

        $maxBytes = 5 * 1024 * 1024;
        $binary = null;

        if ($request->hasFile('avatar')) {
            $file = $request->file('avatar');
            if (! $file || ! $file->isValid()) {
                return response()->json(['message' => 'File foto profil tidak valid.'], 422);
            }
            $realPath = $file->getRealPath();
            if ($realPath === false || ! is_file($realPath)) {
                return response()->json(['message' => 'File foto profil tidak dapat dibaca.'], 422);
            }
            if ((int) filesize($realPath) > $maxBytes) {
                return response()->json(['message' => 'Ukuran foto profil maksimal 5 MB.'], 422);
            }
            $contents = file_get_contents($realPath);
            if ($contents === false || $contents === '') {
                return response()->json(['message' => 'File foto profil tidak dapat dibaca.'], 422);
            }
            $binary = $contents;
        } elseif (isset($validated['avatar_base64']) && trim((string) $validated['avatar_base64']) !== '') {
            $rawBase64 = trim((string) $validated['avatar_base64']);
            if (preg_match('/^data:image\/[a-zA-Z0-9.+-]+;base64,/', $rawBase64, $matches)) {
                $rawBase64 = substr($rawBase64, strpos($rawBase64, ',') + 1);
            } elseif (preg_match('/^data:/i', $rawBase64)) {
                return response()->json(['message' => 'Format gambar tidak valid.'], 422);
            }

            $rawBase64 = preg_replace('/\s+/', '', $rawBase64) ?? '';
            if (strlen($rawBase64) > 8 * 1024 * 1024) {
                return response()->json(['message' => 'Ukuran foto profil maksimal 5 MB.'], 422);
            }

            $decoded = base64_decode($rawBase64, true);
            if ($decoded === false || $decoded === '') {
                return response()->json(['message' => 'Format gambar tidak valid.'], 422);
            }
            if (strlen($decoded) > $maxBytes) {
                return response()->json(['message' => 'Ukuran foto profil maksimal 5 MB.'], 422);
            }
            $binary = $decoded;
        } else {
            return response()->json(['message' => 'File foto profil wajib dikirim.'], 422);
        }

        if (strlen($binary) > $maxBytes) {
            return response()->json(['message' => 'Ukuran foto profil maksimal 5 MB.'], 422);
        }

        $mime = $this->detectAvatarMime($binary);
        if ($mime === null) {
            return response()->json([
                'message' => 'Format foto profil harus JPEG, PNG, atau WebP yang valid.',
            ], 422);
        }

        $info = @getimagesizefromstring($binary);
        if (! is_array($info) || empty($info[0]) || empty($info[1]) || $info[0] > 10000 || $info[1] > 10000) {
            return response()->json(['message' => 'Format gambar tidak valid.'], 422);
        }

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };
        if ($extension === null) {
            return response()->json(['message' => 'Format gambar tidak valid.'], 422);
        }

        $dir = storage_path('app/avatars');
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return response()->json(['message' => 'Gagal menyimpan foto profil.'], 500);
        }

        $filename = 'avatar_' . $authUser->id . '_' . Str::uuid()->toString() . '.' . $extension;
        if (file_put_contents($dir . DIRECTORY_SEPARATOR . $filename, $binary) === false) {
            return response()->json(['message' => 'Gagal menyimpan foto profil.'], 500);
        }

        $avatarUrl = '/api/avatars/' . $filename;

        if ($authUser->avatar_url) {
            $oldFilename = basename((string) (parse_url((string) $authUser->avatar_url, PHP_URL_PATH) ?: $authUser->avatar_url));
            if ($oldFilename !== '' && preg_match('/^avatar_[A-Za-z0-9._-]+$/', $oldFilename)) {
                foreach ([storage_path('app/avatars/' . $oldFilename), public_path('uploads/avatars/' . $oldFilename)] as $oldPath) {
                    if (is_file($oldPath)) {
                        @unlink($oldPath);
                    }
                }
            }
        }

        $authUser->avatar_url = $avatarUrl;
        $authUser->last_seen_at = now();
        $authUser->save();

        $counts = $this->getFollowCounts($authEmail);

        return response()->json([
            'status' => 'ok',
            'avatar_url' => $avatarUrl,
            'user' => array_merge($authUser->fresh()->toArray(), $counts),
        ]);
    }

    public function getMenfess(Request $request): JsonResponse
    {
        $viewerEmail = $this->resolveViewerEmail($request);
        $viewerUid = $this->authenticatedFirebaseUid($request);

        $posts = MenfessPost::where('status', 'published')
            ->with(['talkieUser', 'comments.replies', 'reposts'])
            ->orderByDesc('created_at')
            ->get();

        $avatarMap = $this->buildAvatarMapFromPosts($posts);
        $authorNameMap = $this->buildAuthorNameMapFromPosts($posts);

        return response()->json([
            'data' => $posts->map(
                fn (MenfessPost $post) => $this->formatPost($post, $viewerEmail, $avatarMap, $viewerUid, $authorNameMap)
            )->values(),
        ]);
    }

    public function showMenfess(Request $request, string $id): JsonResponse
    {
        $viewerEmail = $this->resolveViewerEmail($request);
        $viewerUid = $this->authenticatedFirebaseUid($request);

        $post = MenfessPost::where('id', $id)
            ->where('status', 'published')
            ->with(['talkieUser', 'comments.replies', 'reposts'])
            ->first();

        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $avatarMap = $this->buildAvatarMapFromPosts(collect([$post]));
        $authorNameMap = $this->buildAuthorNameMapFromPosts(collect([$post]));

        return response()->json([
            'data' => $this->formatPost($post, $viewerEmail, $avatarMap, $viewerUid, $authorNameMap),
        ]);
    }

    public function storeMenfess(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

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

        $userEmail = strtolower(trim((string) $user->email));
        if (isset($validated['user_email'])
            && strtolower(trim($validated['user_email'])) !== $userEmail) {
            return response()->json(['message' => 'Tidak boleh membuat postingan atas nama akun lain.'], 403);
        }

        $postId = $validated['id'] ?? 'menfess_' . round(microtime(true) * 1000);
        if (MenfessPost::where('id', $postId)->exists()) {
            return response()->json(['message' => 'ID postingan sudah digunakan.'], 409);
        }

        $isAnonymous = $validated['is_anonymous'] ?? true;
        $authorName = $isAnonymous
            ? $validated['author_name']
            : $this->publicAuthorLabel($user->display_name, $user->handle, $validated['author_name']);

        $post = MenfessPost::create([
            'id' => $postId,
            'talkie_user_id' => $user->id,
            'user_email' => $userEmail,
            'author_name' => $authorName,
            'author_handle' => $validated['author_handle'],
            'time_ago' => $validated['time_ago'] ?? 'Baru saja',
            'target_title' => $validated['target_title'] ?? null,
            'content' => $validated['content'],
            'tag' => $validated['tag'],
            'category' => $validated['category'] ?? 'Curhat',
            'base_type' => $validated['base_type'] ?? 'Base Talkie (-Ikie!)',
            'is_anonymous' => $isAnonymous,
            'allow_comments' => $validated['allow_comments'] ?? true,
            'is_user_post' => true,
            'image_path' => $validated['image_path'] ?? null,
            'video_path' => $validated['video_path'] ?? null,
            'status' => 'published',
        ]);

        $post->load(['talkieUser', 'comments.replies', 'reposts']);
        $avatarMap = $this->buildAvatarMapFromPosts(collect([$post]));
        $authorNameMap = $this->buildAuthorNameMapFromPosts(collect([$post]));

        // Notifikasi untuk teman (saling follow) jika user membuat postingan baru
        if (! $post->is_anonymous) {
            $poster = $user;
            $posterName = $poster?->display_name ?: explode('@', $userEmail)[0];
            $following = UserFollow::where('follower_email', $userEmail)
                ->pluck('following_email')
                ->map(fn ($e) => strtolower((string) $e))
                ->all();
            $followers = UserFollow::where('following_email', $userEmail)
                ->pluck('follower_email')
                ->map(fn ($e) => strtolower((string) $e))
                ->all();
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
            'data' => $this->formatPost($post, $userEmail, $avatarMap, $this->authenticatedFirebaseUid($request), $authorNameMap),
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

    public function uploadMenfessVideo(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $allowedMimes = 'mp4,mov,webm,mkv,avi,m4v,3gp';
        $validator = Validator::make($request->all(), [
            'video' => ['required', 'file', "mimes:{$allowedMimes}", 'max:51200'],
        ], [
            'video.required' => 'File video wajib dikirim.',
            'video.uploaded' => 'File video gagal diunggah.',
            'video.file' => 'File video tidak valid.',
            'video.mimes' => 'Format video harus MP4, MOV, WEBM, MKV, AVI, M4V, atau 3GP.',
            'video.max' => 'Ukuran video maksimal 50 MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first('video'),
                'errors' => $validator->errors(),
            ], 422);
        }

        $file = $request->file('video');
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $allowedExtensions = ['mp4', 'mov', 'webm', 'mkv', 'avi', 'm4v', '3gp', 'mpeg', 'mpg'];
        if ($extension === '' || ! in_array($extension, $allowedExtensions, true)) {
            return response()->json([
                'message' => 'Format video harus MP4, MOV, WEBM, MKV, AVI, M4V, atau 3GP.',
            ], 422);
        }

        $path = 'menfess/videos/' . Str::uuid()->toString() . '.' . $extension;
        $stream = fopen($file->getRealPath(), 'r');

        if ($stream === false) {
            return response()->json([
                'message' => 'File video tidak dapat dibaca.',
            ], 422);
        }

        try {
            $disk = Storage::disk('cloudinary');

            if (! $disk->put($path, $stream)) {
                throw new \RuntimeException('Gagal menyimpan video ke Cloudinary.');
            }

            $url = $disk->url($path);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Gagal mengunggah video ke Cloudinary.',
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
                'message' => 'URL video Cloudinary tidak valid.',
            ], 500);
        }

        return response()->json([
            'status' => 'ok',
            'video_url' => $url,
        ]);
    }

    public function toggleLike(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $validated = $request->validate([
            'liker_email' => ['nullable', 'email'],
        ]);

        $likerEmail = strtolower(trim((string) $user->email));
        if (isset($validated['liker_email'])
            && strtolower(trim($validated['liker_email'])) !== $likerEmail) {
            return response()->json(['message' => 'Tidak boleh memanipulasi like akun lain.'], 403);
        }

        $viewerUid = $this->authenticatedFirebaseUid($request);
        $result = DB::transaction(function () use ($id, $viewerUid) {
            $locked = MenfessPost::whereKey($id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }

            $existing = MenfessPostLike::where('post_id', $locked->id)
                ->where('user_id', $viewerUid)
                ->first();
            $didLike = false;
            if ($existing) {
                $existing->delete();
            } else {
                try {
                    MenfessPostLike::create([
                        'post_id' => $locked->id,
                        'user_id' => $viewerUid,
                    ]);
                } catch (QueryException $e) {
                    if (! MenfessPostLike::where('post_id', $locked->id)->where('user_id', $viewerUid)->exists()) {
                        throw $e;
                    }
                }
                $didLike = true;
            }

            $locked->likes_count = (int) ($locked->legacy_likes_count ?? 0)
                + MenfessPostLike::where('post_id', $locked->id)->count();
            $locked->save();

            return [$locked, $didLike];
        });

        if (! $result) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        [$freshPost, $didLike] = $result;
        $isLiked = MenfessPostLike::where('post_id', $freshPost->id)
            ->where('user_id', $viewerUid)
            ->exists();

        $ownerEmail = strtolower((string) ($freshPost->user_email ?? ''));
        if ($didLike && $ownerEmail !== '' && $likerEmail !== $ownerEmail) {
            $liker = $user;
            $likerName = $liker?->display_name ?: explode('@', $likerEmail)[0];
            $preview = mb_strimwidth($freshPost->content, 0, 70, '...');
            $isConfess = strtolower((string) $freshPost->category) === 'confess' || $freshPost->is_anonymous;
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
                relatedPostId: $freshPost->id,
            );
        }

        return response()->json([
            'status' => 'ok',
            'likes_count' => (int) $freshPost->likes_count,
            'is_liked' => $isLiked,
        ]);
    }

    public function toggleRepost(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $validated = $request->validate([
            'action' => ['nullable', 'in:repost,unrepost,toggle'],
            'privacy' => ['nullable', 'in:' . implode(',', MenfessRepost::PRIVACY_VALUES)],
            'is_reposted' => ['nullable', 'boolean'],
            'user_email' => ['nullable', 'email'],
            'repost_count' => ['nullable', 'integer'],
        ]);

        $userEmail = strtolower(trim((string) $user->email));
        if (isset($validated['user_email'])
            && strtolower(trim($validated['user_email'])) !== $userEmail) {
            return response()->json(['message' => 'Tidak boleh mengubah repost akun lain.'], 403);
        }

        $existing = MenfessRepost::where('post_id', $post->id)
            ->where('user_email', $userEmail)
            ->first();
        $currentlyReposted = (bool) $existing;

        $action = $validated['action'] ?? null;
        if ($action === null) {
            if ($request->has('is_reposted')) {
                $shouldRepost = $request->boolean('is_reposted');
            } else {
                $action = 'toggle';
            }
        }

        if (isset($shouldRepost)) {
            // legacy handled above
        } elseif ($action === 'repost') {
            $shouldRepost = true;
        } elseif ($action === 'unrepost') {
            $shouldRepost = false;
        } else {
            $shouldRepost = ! $currentlyReposted;
        }

        $privacy = $validated['privacy'] ?? null;
        $postFound = false;
        $existing = DB::transaction(function () use ($post, $userEmail, $shouldRepost, $privacy, &$postFound) {
            $lockedPost = MenfessPost::whereKey($post->id)->lockForUpdate()->first();
            if (! $lockedPost) {
                return null;
            }
            $postFound = true;

            $row = MenfessRepost::where('post_id', $lockedPost->id)
                ->where('user_email', $userEmail)
                ->first();

            if ($shouldRepost) {
                if ($row) {
                    if ($privacy !== null && $row->privacy !== $privacy) {
                        $row->privacy = $privacy;
                        $row->save();
                    }
                } else {
                    try {
                        $row = MenfessRepost::create([
                            'post_id' => $lockedPost->id,
                            'user_email' => $userEmail,
                            'privacy' => $privacy ?? MenfessRepost::PRIVACY_EVERYONE,
                        ]);
                    } catch (QueryException $e) {
                        $row = MenfessRepost::where('post_id', $lockedPost->id)
                            ->where('user_email', $userEmail)
                            ->first();
                        if (! $row) {
                            throw $e;
                        }
                        if ($privacy !== null && $row->privacy !== $privacy) {
                            $row->privacy = $privacy;
                            $row->save();
                        }
                    }
                }
            } elseif ($row) {
                $row->delete();
                $row = null;
            }

            return $row;
        });

        if (! $postFound) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $freshPost = $post->fresh();
        $this->refreshPostRepostCount($freshPost);

        return response()->json([
            'status' => 'ok',
            'is_reposted' => $existing !== null,
            'repost_privacy' => $existing?->privacy,
            'repost_count' => $freshPost ? $this->visibleRepostCount($freshPost, $userEmail) : 0,
        ]);
    }

    public function updateRepostPrivacy(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $validated = $request->validate([
            'privacy' => ['required', 'in:' . implode(',', MenfessRepost::PRIVACY_VALUES)],
            'user_email' => ['nullable', 'email'],
        ]);

        $userEmail = strtolower(trim((string) $user->email));
        if (isset($validated['user_email'])
            && strtolower(trim($validated['user_email'])) !== $userEmail) {
            return response()->json(['message' => 'Tidak boleh mengubah repost akun lain.'], 403);
        }

        $existing = MenfessRepost::where('post_id', $post->id)
            ->where('user_email', $userEmail)
            ->first();
        if (! $existing) {
            return response()->json(['message' => 'Repost tidak ditemukan.'], 404);
        }

        $existing->privacy = $validated['privacy'];
        $existing->save();

        return response()->json([
            'status' => 'ok',
            'is_reposted' => true,
            'repost_privacy' => $existing->privacy,
            'repost_count' => $this->visibleRepostCount($post->fresh(), $userEmail),
        ]);
    }

    public function toggleSave(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $validated = $request->validate([
            'user_email' => ['nullable', 'email'],
        ]);
        $userEmail = strtolower(trim((string) $user->email));
        if (isset($validated['user_email'])
            && strtolower(trim($validated['user_email'])) !== $userEmail) {
            return response()->json(['message' => 'Tidak boleh memanipulasi simpanan akun lain.'], 403);
        }

        $viewerUid = $this->authenticatedFirebaseUid($request);
        $saved = DB::transaction(function () use ($id, $viewerUid) {
            $locked = MenfessPost::whereKey($id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }

            $existing = MenfessPostSave::where('post_id', $locked->id)
                ->where('user_id', $viewerUid)
                ->first();
            if ($existing) {
                $existing->delete();

                return false;
            }

            try {
                MenfessPostSave::create([
                    'post_id' => $locked->id,
                    'user_id' => $viewerUid,
                ]);
            } catch (QueryException $e) {
                if (! MenfessPostSave::where('post_id', $locked->id)->where('user_id', $viewerUid)->exists()) {
                    throw $e;
                }
            }

            return true;
        });

        if ($saved === null) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        $isSaved = MenfessPostSave::where('post_id', $post->id)
            ->where('user_id', $viewerUid)
            ->exists();

        return response()->json(['status' => 'ok', 'is_saved' => $isSaved]);
    }

    public function destroyMenfess(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        if (! $this->ownsPost($user, $post)) {
            return response()->json(['message' => 'Tidak boleh menghapus postingan akun lain.'], 403);
        }

        $deletedComments = 0;
        DB::transaction(function () use ($post, &$deletedComments) {
            $commentIds = MenfessComment::where('post_id', $post->id)->pluck('id')->all();
            if ($commentIds !== []) {
                MenfessCommentLike::whereIn('comment_id', $commentIds)->delete();
            }
            MenfessPostLike::where('post_id', $post->id)->delete();
            MenfessPostSave::where('post_id', $post->id)->delete();
            MenfessRepost::where('post_id', $post->id)->delete();
            $deletedComments = MenfessComment::where('post_id', $post->id)->delete();
            $post->delete();
        });

        return response()->json([
            'status' => 'deleted',
            'id' => $post->id,
            'deleted_comments' => $deletedComments,
        ]);
    }

    public function storeComment(Request $request, string $postId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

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

        $userEmail = strtolower(trim((string) $user->email));
        if (isset($validated['user_email'])
            && strtolower(trim($validated['user_email'])) !== $userEmail) {
            return response()->json(['message' => 'Tidak boleh membuat komentar atas nama akun lain.'], 403);
        }

        $commentId = $validated['id'] ?? 'c_' . round(microtime(true) * 1000);
        $parentId = $validated['parent_id'] ?? null;
        if ($parentId === '') {
            $parentId = null;
        }

        $text = trim((string) ($validated['text'] ?? ''));
        $imagePath = $validated['image_path'] ?? null;
        if ($text === '' && ($imagePath === null || trim($imagePath) === '')) {
            return response()->json(['message' => 'Komentar tidak boleh kosong.'], 422);
        }

        $conflict = false;
        $parentInvalid = false;
        $postMissing = false;
        $comment = DB::transaction(function () use ($post, $commentId, $parentId, $userEmail, $validated, $text, $imagePath, &$conflict, &$parentInvalid, &$postMissing) {
            $lockedPost = MenfessPost::whereKey($post->id)->lockForUpdate()->first();
            if (! $lockedPost) {
                $postMissing = true;

                return null;
            }
            if (MenfessComment::whereKey($commentId)->exists()) {
                $conflict = true;

                return null;
            }
            if ($parentId !== null) {
                $parent = MenfessComment::whereKey($parentId)
                    ->where('post_id', $lockedPost->id)
                    ->lockForUpdate()
                    ->first();
                if (! $parent) {
                    $parentInvalid = true;

                    return null;
                }
            }

            $created = MenfessComment::create([
                'id' => $commentId,
                'post_id' => $lockedPost->id,
                'parent_id' => $parentId,
                'user_email' => $userEmail,
                'author_name' => $validated['author_name'],
                'time_ago' => $validated['time_ago'] ?? 'Baru saja',
                'text' => $text,
                'avatar_initials' => $validated['avatar_initials'] ?? 'TK',
                'avatar_bg_color' => $validated['avatar_bg_color'] ?? '#38BDF8',
                'reply_to_user' => $validated['reply_to_user'] ?? null,
                'image_path' => $imagePath,
            ]);
            $lockedPost->replies_count = MenfessComment::where('post_id', $lockedPost->id)->count();
            $lockedPost->save();

            return $created;
        });

        if ($postMissing) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }
        if ($conflict) {
            return response()->json(['message' => 'ID komentar sudah digunakan.'], 409);
        }
        if ($parentInvalid || ! $comment) {
            return response()->json(['message' => 'Komentar induk tidak ditemukan pada postingan ini.'], 422);
        }

        $comment->load('replies');

        $avatarMap = [$userEmail => $user->avatar_url];

        $ownerEmail = strtolower((string) ($post->user_email ?? ''));
        if ($userEmail !== null) {
            $commenter = $user;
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
            'replies_count' => (int) MenfessPost::whereKey($post->id)->value('replies_count'),
            'data' => $this->formatComment($comment, $avatarMap, $userEmail, $this->authenticatedFirebaseUid($request)),
        ], 201);
    }

    public function updateComment(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $comment = MenfessComment::find($id);
        if (! $comment) {
            return response()->json(['message' => 'Comment not found'], 404);
        }

        if (! $this->ownsComment($user, $comment)) {
            return response()->json(['message' => 'Tidak boleh mengubah komentar akun lain.'], 403);
        }

        $validated = $request->validate([
            'text' => ['nullable', 'string', 'max:5000'],
            'user_email' => ['nullable', 'email'],
        ]);

        $viewerEmail = strtolower(trim((string) $user->email));
        if (isset($validated['user_email'])
            && strtolower(trim($validated['user_email'])) !== $viewerEmail) {
            return response()->json(['message' => 'Tidak boleh mengubah komentar akun lain.'], 403);
        }

        $newText = trim((string) ($validated['text'] ?? ''));
        $hasImage = trim((string) ($comment->image_path ?? '')) !== '';
        if ($newText === '' && ! $hasImage) {
            return response()->json(['message' => 'Komentar tidak boleh kosong.'], 422);
        }

        $comment->text = $newText;
        $comment->save();
        $comment->load('replies');

        $avatarMap = [$viewerEmail => $user->avatar_url];

        return response()->json([
            'status' => 'updated',
            'data' => $this->formatComment($comment, $avatarMap, $viewerEmail, $this->authenticatedFirebaseUid($request)),
        ]);
    }

    public function destroyComment(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $comment = MenfessComment::find($id);
        if (! $comment) {
            return response()->json(['message' => 'Comment not found'], 404);
        }

        if (! $this->ownsComment($user, $comment)) {
            return response()->json(['message' => 'Tidak boleh menghapus komentar akun lain.'], 403);
        }

        $deletedCount = 0;
        $postId = $comment->post_id;
        DB::transaction(function () use ($comment, $postId, &$deletedCount) {
            $lockedPost = MenfessPost::whereKey($postId)->lockForUpdate()->first();
            $all = MenfessComment::where('post_id', $postId)
                ->get(['id', 'parent_id'])
                ->groupBy('parent_id');
            $toDelete = [$comment->id];
            $queue = [$comment->id];
            while ($queue !== []) {
                $current = array_shift($queue);
                foreach ($all->get($current, collect()) as $child) {
                    $childId = (string) $child->id;
                    if (! in_array($childId, $toDelete, true)) {
                        $toDelete[] = $childId;
                        $queue[] = $childId;
                    }
                }
            }

            $deletedCount = MenfessCommentLike::whereIn('comment_id', $toDelete)->delete();
            $deletedCount = MenfessComment::whereIn('id', $toDelete)->delete();
            if ($lockedPost) {
                $lockedPost->replies_count = MenfessComment::where('post_id', $lockedPost->id)->count();
                $lockedPost->save();
            }
        });

        $remainingCount = MenfessPost::whereKey($postId)->value('replies_count');

        return response()->json([
            'status' => 'deleted',
            'id' => $comment->id,
            'post_id' => $postId,
            'deleted_count' => $deletedCount,
            'replies_count' => (int) $remainingCount,
        ]);
    }

    public function toggleCommentLike(Request $request, string $commentId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $comment = MenfessComment::find($commentId);
        if (! $comment) {
            return response()->json(['message' => 'Comment not found'], 404);
        }

        $validated = $request->validate([
            'liker_email' => ['nullable', 'email'],
        ]);

        $viewerEmail = strtolower(trim((string) $user->email));
        if (isset($validated['liker_email'])
            && strtolower(trim($validated['liker_email'])) !== $viewerEmail) {
            return response()->json(['message' => 'Tidak boleh memanipulasi like komentar akun lain.'], 403);
        }

        $viewerUid = $this->authenticatedFirebaseUid($request);
        $result = DB::transaction(function () use ($commentId, $viewerUid) {
            $locked = MenfessComment::whereKey($commentId)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }

            $existing = MenfessCommentLike::where('comment_id', $locked->id)
                ->where('user_id', $viewerUid)
                ->first();
            if ($existing) {
                $existing->delete();
            } else {
                try {
                    MenfessCommentLike::create([
                        'comment_id' => $locked->id,
                        'user_id' => $viewerUid,
                    ]);
                } catch (QueryException $e) {
                    if (! MenfessCommentLike::where('comment_id', $locked->id)->where('user_id', $viewerUid)->exists()) {
                        throw $e;
                    }
                }
            }

            $locked->likes_count = (int) ($locked->legacy_likes_count ?? 0)
                + MenfessCommentLike::where('comment_id', $locked->id)->count();
            $locked->save();

            return $locked;
        });

        if (! $result) {
            return response()->json(['message' => 'Comment not found'], 404);
        }

        $isLiked = MenfessCommentLike::where('comment_id', $commentId)
            ->where('user_id', $viewerUid)
            ->exists();

        return response()->json([
            'status' => 'ok',
            'likes_count' => (int) $result->likes_count,
            'is_liked' => $isLiked,
        ]);
    }

    public function getChats(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $viewerEmail = strtolower(trim((string) $user->email));
        if ($viewerEmail === '') {
            return response()->json(['message' => 'Email akun tidak tersedia.'], 422);
        }

        $rooms = ChatRoom::with('messages.pollVotes')
            ->where(function ($q) use ($viewerEmail) {
                $q->whereRaw('LOWER(creator_email) = ?', [$viewerEmail])
                    ->orWhereRaw('LOWER(recipient_email) = ?', [$viewerEmail]);
            })
            ->orderByDesc('updated_at')
            ->get();

        $this->markChatMessagesDelivered($rooms, $viewerEmail);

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
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $viewerEmail = strtolower(trim((string) $user->email));
        $room = ChatRoom::with('messages.pollVotes')->find($chatId);
        if (! $room || ! $this->isChatParticipant($room, $viewerEmail)) {
            return response()->json(['message' => 'Chat room not found'], 404);
        }

        $this->markChatMessagesDelivered(collect([$room]), $viewerEmail);

        $peerMap = $this->buildChatPeerUserMap(collect([$room]), $viewerEmail);
        $friendSet = $this->buildFriendEmailSet($viewerEmail);

        return response()->json([
            'data' => $this->formatChatRoom($room, $viewerEmail, $peerMap, $friendSet),
        ]);
    }

    public function greetUser(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $validated = $request->validate([
            'sender_email' => ['nullable', 'email'],
            'recipient_email' => ['required', 'email'],
            'message' => ['nullable', 'string', 'max:500'],
            'send_greeting' => ['nullable', 'boolean'],
        ]);

        $senderEmail = strtolower(trim((string) $user->email));
        $recipientEmail = strtolower(trim($validated['recipient_email']));
        if (isset($validated['sender_email'])
            && strtolower(trim($validated['sender_email'])) !== $senderEmail) {
            return response()->json(['message' => 'Tidak boleh menyapa atas nama akun lain.'], 403);
        }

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
                'unread_count' => 0,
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

            $sender = $user;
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

        $room->load('messages.pollVotes');
        $peerMap = $this->buildChatPeerUserMap(collect([$room]), $senderEmail);
        $friendSet = $this->buildFriendEmailSet($senderEmail);

        return response()->json([
            'status' => 'ok',
            'data' => $this->formatChatRoom($room, $senderEmail, $peerMap, $friendSet),
        ]);
    }

    public function storeChat(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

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

        $authEmail = strtolower(trim((string) $user->email));
        if (isset($validated['creator_email'])
            && strtolower(trim((string) $validated['creator_email'])) !== $authEmail) {
            return response()->json(['message' => 'Tidak boleh membuat chat atas nama akun lain.'], 403);
        }
        if (isset($validated['sender_email'])
            && strtolower(trim((string) $validated['sender_email'])) !== $authEmail) {
            return response()->json(['message' => 'Tidak boleh mengirim pesan atas nama akun lain.'], 403);
        }

        $roomId = $validated['id'] ?? 'chat_' . round(microtime(true) * 1000);
        $timeStr = $validated['last_time'] ?? now()->format('H:i');

        $creatorEmail = $authEmail;
        $recipientEmail = ! empty($validated['recipient_email'])
            ? strtolower(trim((string) $validated['recipient_email']))
            : null;

        if ($recipientEmail !== null) {
            if ($recipientEmail === $authEmail) {
                return response()->json(['message' => 'Tidak bisa memulai chat dengan akun sendiri.'], 422);
            }
            if (! TalkieUser::where('email', $recipientEmail)->exists()) {
                return response()->json(['message' => 'Akun tujuan tidak ditemukan.'], 422);
            }
        }

        $trimmedName = trim($validated['name']);
        if (! $recipientEmail && $trimmedName !== '') {
            $cleanHandle = '@' . ltrim($trimmedName, '@');
            $matchedUser = TalkieUser::where(function ($q) use ($trimmedName, $cleanHandle) {
                $q->whereRaw('LOWER(display_name) = ?', [strtolower($trimmedName)])
                    ->orWhereRaw('LOWER(handle) = ?', [strtolower($cleanHandle)]);
            })->first();
            if ($matchedUser && strtolower($matchedUser->email) !== $authEmail) {
                $recipientEmail = strtolower($matchedUser->email);
            }
        }

        // Cari ruang obrolan yang sudah ada agar history chat lama tetap terjaga
        $existingDirect = null;
        if ($recipientEmail) {
            $existingDirect = ChatRoom::where(function ($q) use ($authEmail, $recipientEmail) {
                $q->whereRaw('LOWER(creator_email) = ?', [$authEmail])
                    ->whereRaw('LOWER(recipient_email) = ?', [$recipientEmail]);
            })->orWhere(function ($q) use ($authEmail, $recipientEmail) {
                $q->whereRaw('LOWER(creator_email) = ?', [$recipientEmail])
                    ->whereRaw('LOWER(recipient_email) = ?', [$authEmail]);
            })->first();
        }

        if (! $existingDirect && $trimmedName !== '') {
            $nameQuery = ChatRoom::where(function ($q) use ($authEmail, $trimmedName) {
                $q->where(function ($creator) use ($authEmail, $trimmedName) {
                    $creator->whereRaw('LOWER(creator_email) = ?', [$authEmail])
                        ->whereRaw('LOWER(name) = ?', [strtolower($trimmedName)]);
                })->orWhere(function ($recipient) use ($authEmail, $trimmedName) {
                    $recipient->whereRaw('LOWER(recipient_email) = ?', [$authEmail])
                        ->whereRaw('LOWER(name) = ?', [strtolower($trimmedName)]);
                });
            });

            if ($recipientEmail) {
                // Jangan mencampur pesan ke ruang milik partner lain yang namanya kebetulan sama.
                $nameQuery->where(function ($q) use ($authEmail, $recipientEmail) {
                    $q->where(function ($mine) use ($authEmail, $recipientEmail) {
                        $mine->whereRaw('LOWER(creator_email) = ?', [$authEmail])
                            ->where(function ($peer) use ($recipientEmail) {
                                $peer->whereNull('recipient_email')
                                    ->orWhereRaw("TRIM(recipient_email) = ''")
                                    ->orWhereRaw('LOWER(recipient_email) = ?', [$recipientEmail]);
                            });
                    })->orWhere(function ($theirs) use ($authEmail, $recipientEmail) {
                        $theirs->whereRaw('LOWER(recipient_email) = ?', [$authEmail])
                            ->whereRaw('LOWER(creator_email) = ?', [$recipientEmail]);
                    });
                });
            }

            $existingDirect = $nameQuery->first();
        }

        if ($existingDirect) {
            $room = $existingDirect;
            if (empty($room->recipient_email) && $recipientEmail) {
                $room->recipient_email = $recipientEmail;
            }
            $room->last_message = $validated['initial_message'];
            $room->last_time = $timeStr;
            if ($recipientEmail) {
                $room->unread_count = (int) $room->unread_count + 1;
            }
            $room->touch();
            $room->save();
        } else {
            if (ChatRoom::whereKey($roomId)->exists()) {
                return response()->json(['message' => 'ID chat sudah digunakan.'], 409);
            }
            $room = ChatRoom::create([
                'id' => $roomId,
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
                'unread_count' => $recipientEmail ? 1 : 0,
                'last_message' => $validated['initial_message'],
                'last_time' => $timeStr,
            ]);
        }

        $msgId = $validated['initial_message_id'] ?? 'msg_' . round(microtime(true) * 1000);
        $existingMsg = ChatMessage::whereKey($msgId)->first();
        if ($existingMsg) {
            if ($existingMsg->chat_room_id !== $room->id
                || strtolower((string) $existingMsg->sender_email) !== $authEmail) {
                return response()->json(['message' => 'ID pesan sudah digunakan.'], 409);
            }
        } else {
            ChatMessage::create([
                'id' => $msgId,
                'chat_room_id' => $room->id,
                'sender_email' => $authEmail,
                'is_me' => true,
                'text' => $validated['initial_message'],
                'time' => $timeStr,
                'type' => 'text',
            ]);
        }

        if ($room->recipient_email && strtolower((string) $room->recipient_email) !== $authEmail) {
            $senderName = $room->is_anonim
                ? 'Pesan Anonim'
                : ($user->display_name ?: explode('@', $authEmail)[0]);
            app(FcmNotificationService::class)->notifyUser(
                recipientEmail: strtolower((string) $room->recipient_email),
                actorEmail: $authEmail,
                actorName: $senderName,
                actorAvatarUrl: $room->is_anonim ? null : $user->avatar_url,
                type: 'message',
                title: "Pesan baru dari {$senderName}",
                body: mb_strimwidth($validated['initial_message'], 0, 100, '...'),
                relatedChatId: $room->id,
            );
        }

        $room->load('messages.pollVotes');
        $viewer = $authEmail;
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
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $room = ChatRoom::find($chatId);
        $authEmail = strtolower(trim((string) $user->email));
        if (! $room || ! $this->isChatParticipant($room, $authEmail)) {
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

        if (isset($validated['sender_email'])
            && strtolower(trim((string) $validated['sender_email'])) !== $authEmail) {
            return response()->json(['message' => 'Tidak boleh mengirim pesan atas nama akun lain.'], 403);
        }

        $msgId = $validated['id'] ?? 'msg_' . round(microtime(true) * 1000);
        $timeStr = $validated['time'] ?? now()->format('H:i');
        $senderEmail = $authEmail;

        $existingMsg = ChatMessage::whereKey($msgId)->first();
        if ($existingMsg) {
            if ($existingMsg->chat_room_id !== $room->id
                || strtolower((string) $existingMsg->sender_email) !== $senderEmail) {
                return response()->json(['message' => 'ID pesan sudah digunakan.'], 409);
            }
            return response()->json(['status' => 'created', 'id' => $existingMsg->id], 201);
        }

        $creator = strtolower((string) ($room->creator_email ?? ''));
        $recipient = strtolower((string) ($room->recipient_email ?? ''));
        $targetEmail = null;
        if ($creator === $senderEmail && $recipient !== '') {
            $targetEmail = $recipient;
        } elseif ($recipient === $senderEmail && $creator !== '') {
            $targetEmail = $creator;
        }
        if ($targetEmail === $senderEmail) {
            $targetEmail = null;
        }

        $msg = ChatMessage::create([
            'id' => $msgId,
            'chat_room_id' => $room->id,
            'sender_email' => $senderEmail,
            'is_me' => $creator === $senderEmail || $recipient === '',
            'text' => $validated['text'] ?? '',
            'time' => $timeStr,
            'type' => $validated['type'] ?? 'text',
            'media_path' => $validated['media_path'] ?? null,
            'file_name' => $validated['file_name'] ?? null,
            'file_size' => $validated['file_size'] ?? null,
            'duration' => $validated['duration'] ?? null,
        ]);

        $room->last_message = $validated['last_message'] ?? ($validated['text'] ?: 'Pesan baru');
        $room->last_time = $timeStr;
        if ($targetEmail !== null) {
            $room->unread_count = (int) $room->unread_count + 1;
        }
        $room->touch();
        $room->save();

        if ($targetEmail !== null) {
            $senderName = $room->is_anonim
                ? 'Pesan Anonim'
                : ($user->display_name ?: explode('@', $senderEmail)[0]);
            $preview = $validated['last_message'] ?? ($validated['text'] ?: 'Mengirim lampiran baru');
            app(FcmNotificationService::class)->notifyUser(
                recipientEmail: $targetEmail,
                actorEmail: $senderEmail,
                actorName: $senderName,
                actorAvatarUrl: $room->is_anonim ? null : $user->avatar_url,
                type: 'message',
                title: "Pesan baru dari {$senderName}",
                body: mb_strimwidth((string) $preview, 0, 100, '...'),
                relatedChatId: $room->id,
            );
        }

        return response()->json(['status' => 'created', 'id' => $msg->id], 201);
    }

    public function voteChatPoll(Request $request, string $chatId, string $messageId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $authEmail = strtolower(trim((string) $user->email));
        $room = ChatRoom::find($chatId);
        if (! $room || ! $this->isChatParticipant($room, $authEmail)) {
            return response()->json(['message' => 'Chat room not found'], 404);
        }

        $message = ChatMessage::find($messageId);
        if (! $message || $message->chat_room_id !== $room->id) {
            return response()->json(['message' => 'Pesan tidak ditemukan.'], 404);
        }
        if ($message->type !== 'poll') {
            return response()->json(['message' => 'Pesan ini bukan polling.'], 422);
        }

        $validated = $request->validate([
            'option_index' => ['required', 'integer', 'min:0'],
        ]);

        $payload = json_decode((string) $message->text, true);
        $options = is_array($payload) ? ($payload['options'] ?? null) : null;
        $optionIndex = (int) $validated['option_index'];
        if (! is_array($options) || $optionIndex >= count($options)) {
            return response()->json(['message' => 'Opsi polling tidak valid.'], 422);
        }

        ChatPollVote::updateOrCreate(
            [
                'chat_message_id' => $message->id,
                'voter_email' => $authEmail,
            ],
            [
                'option_index' => $optionIndex,
            ]
        );

        $counts = [];
        $rows = ChatPollVote::where('chat_message_id', $message->id)
            ->selectRaw('option_index, COUNT(*) as total')
            ->groupBy('option_index')
            ->get();
        foreach ($rows as $row) {
            $counts[(string) ((int) $row->option_index)] = (int) $row->total;
        }

        return response()->json([
            'status' => 'ok',
            'data' => [
                'message_id' => $message->id,
                'poll_votes' => (object) $counts,
                'poll_my_vote' => $optionIndex,
            ],
        ]);
    }

    public function markChatAsRead(Request $request, string $chatId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $room = ChatRoom::find($chatId);
        $authEmail = strtolower(trim((string) $user->email));
        if (! $room || ! $this->isChatParticipant($room, $authEmail)) {
            return response()->json(['message' => 'Chat room not found'], 404);
        }
        $room->unread_count = 0;
        $room->save();

        $now = now();
        $incomingQuery = ChatMessage::where('chat_room_id', $room->id)
            ->whereNotNull('sender_email')
            ->whereRaw('LOWER(sender_email) <> ?', [$authEmail]);
        (clone $incomingQuery)
            ->whereNull('delivered_at')
            ->update(['delivered_at' => $now]);
        (clone $incomingQuery)
            ->whereNull('read_at')
            ->update(['read_at' => $now]);

        return response()->json(['status' => 'ok']);
    }

    public function uploadChatMedia(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user) {
            return response()->json(['message' => 'Profil pengguna belum tersinkron.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'file' => ['required', 'file', 'max:20480'],
        ], [
            'file.required' => 'File wajib dikirim.',
            'file.uploaded' => 'File gagal diunggah.',
            'file.file' => 'File tidak valid.',
            'file.max' => 'Ukuran file maksimal 20 MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first('file'),
                'errors' => $validator->errors(),
            ], 422);
        }

        $file = $request->file('file');
        $originalName = trim((string) $file->getClientOriginalName());
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $allowedExtensions = [
            'jpg', 'jpeg', 'png', 'webp', 'gif',
            'mp4', 'mov', 'webm', 'm4v', '3gp',
            'mp3', 'wav', 'm4a', 'ogg', 'aac', 'opus', 'flac',
            'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
            'txt', 'zip', 'rar', '7z',
        ];

        if ($extension === '' || ! in_array($extension, $allowedExtensions, true)) {
            return response()->json([
                'message' => 'Format file tidak didukung.',
            ], 422);
        }

        $path = 'chat/' . Str::uuid()->toString() . '.' . $extension;
        $stream = fopen($file->getRealPath(), 'r');

        if ($stream === false) {
            return response()->json([
                'message' => 'File tidak dapat dibaca.',
            ], 422);
        }

        try {
            $disk = Storage::disk('cloudinary');

            if (! $disk->put($path, $stream)) {
                throw new \RuntimeException('Gagal menyimpan file ke Cloudinary.');
            }

            $url = $disk->url($path);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Gagal mengunggah file ke Cloudinary.',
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
                'message' => 'URL file Cloudinary tidak valid.',
            ], 500);
        }

        $bytes = (int) $file->getSize();
        if ($bytes >= 1024 * 1024) {
            $sizeLabel = round($bytes / (1024 * 1024), 1) . ' MB';
        } else {
            $sizeLabel = max(1, (int) round($bytes / 1024)) . ' KB';
        }

        return response()->json([
            'status' => 'ok',
            'media_url' => $url,
            'file_name' => $originalName !== '' ? $originalName : basename($path),
            'file_size' => $sizeLabel,
            'mime' => (string) $file->getMimeType(),
        ]);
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

    private function isChatParticipant(ChatRoom $room, string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return false;
        }

        return strtolower(trim((string) ($room->creator_email ?? ''))) === $email
            || strtolower(trim((string) ($room->recipient_email ?? ''))) === $email;
    }

    private function detectAvatarMime(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }

        $mime = null;
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_buffer($finfo, $binary);
                finfo_close($finfo);
                if (is_string($detected) && trim($detected) !== '') {
                    $mime = strtolower(trim($detected));
                }
            }
        }

        $info = @getimagesizefromstring($binary);
        $imageMime = is_array($info) && isset($info['mime']) ? strtolower((string) $info['mime']) : null;
        if ($mime === null || $mime === '' || $mime === 'application/octet-stream') {
            $mime = $imageMime;
        }

        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return null;
        }
        if ($imageMime === null || $imageMime !== $mime) {
            return null;
        }

        return $mime;
    }

    private function resolveViewerEmail(Request $request): string
    {
        $user = $this->authenticatedUser($request);
        if ($user && trim((string) $user->email) !== '') {
            return strtolower(trim((string) $user->email));
        }

        $claimEmail = $request->attributes->get('firebase_email');
        if (is_string($claimEmail) && filter_var(trim($claimEmail), FILTER_VALIDATE_EMAIL)) {
            return strtolower(trim($claimEmail));
        }

        return '';
    }

    private function ownsPost(TalkieUser $user, MenfessPost $post): bool
    {
        $userEmail = strtolower(trim((string) $user->email));
        $ownerEmail = strtolower(trim((string) ($post->user_email ?? '')));

        if ($post->talkie_user_id !== null) {
            return (string) $post->talkie_user_id === (string) $user->id;
        }

        return $ownerEmail !== '' && $ownerEmail === $userEmail;
    }

    private function ownsComment(TalkieUser $user, MenfessComment $comment): bool
    {
        $userEmail = strtolower(trim((string) $user->email));
        $ownerEmail = strtolower(trim((string) ($comment->user_email ?? '')));

        return $ownerEmail !== '' && $ownerEmail === $userEmail;
    }

    private function friendSetFor(string $viewerEmail): array
    {
        $viewerEmail = strtolower(trim($viewerEmail));
        if ($viewerEmail === '') {
            return [];
        }
        if (! array_key_exists($viewerEmail, $this->friendSetCache)) {
            $this->friendSetCache[$viewerEmail] = $this->buildFriendEmailSet($viewerEmail);
        }

        return $this->friendSetCache[$viewerEmail];
    }

    private function isRepostVisible(MenfessRepost $row, string $viewerEmail, array $friendSet): bool
    {
        $viewerEmail = strtolower(trim($viewerEmail));
        $rowOwner = strtolower(trim((string) $row->user_email));

        if ($viewerEmail !== '' && $rowOwner === $viewerEmail) {
            return true;
        }
        if ($row->privacy === MenfessRepost::PRIVACY_EVERYONE) {
            return true;
        }
        if ($viewerEmail === '') {
            return false;
        }
        if ($row->privacy === MenfessRepost::PRIVACY_FRIENDS) {
            return isset($friendSet[$rowOwner]);
        }

        return false;
    }

    private function visibleRepostCount(MenfessPost $post, string $viewerEmail): int
    {
        $legacy = (int) ($post->legacy_repost_count ?? 0);
        $rows = $post->relationLoaded('reposts')
            ? $post->reposts
            : MenfessRepost::where('post_id', $post->id)->get();
        $friendSet = $this->friendSetFor($viewerEmail);
        $visibleRows = $rows->filter(
            fn (MenfessRepost $row) => $this->isRepostVisible($row, $viewerEmail, $friendSet)
        )->count();

        return $legacy + $visibleRows;
    }

    private function refreshPostRepostCount(?MenfessPost $post): void
    {
        if (! $post) {
            return;
        }
        $legacy = (int) ($post->legacy_repost_count ?? 0);
        $totalRows = MenfessRepost::where('post_id', $post->id)->count();
        MenfessPost::whereKey($post->id)->update([
            'repost_count' => $legacy + $totalRows,
        ]);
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

    private function buildAuthorNameMapFromPosts($posts): array
    {
        $emails = [];
        foreach ($posts as $post) {
            if ($post->user_email) {
                $emails[] = strtolower((string) $post->user_email);
            }
            if ($post->relationLoaded('talkieUser') && $post->talkieUser?->email) {
                $emails[] = strtolower((string) $post->talkieUser->email);
            }
        }

        $emails = array_values(array_unique($emails));
        if (empty($emails)) {
            return [];
        }

        $map = [];
        $users = TalkieUser::whereIn('email', $emails)
            ->get(['email', 'display_name', 'handle']);

        foreach ($users as $user) {
            $email = strtolower((string) $user->email);
            $label = $this->publicAuthorLabel($user->display_name, $user->handle);
            if ($label !== '') {
                $map[$email] = $label;
            }
        }

        return $map;
    }

    private function publicAuthorLabel(?string $displayName, ?string $handle, string $fallback = ''): string
    {
        $displayName = trim((string) $displayName);
        $rawHandle = ltrim(trim((string) $handle), '@');
        $formattedHandle = $rawHandle !== '' ? '@' . $rawHandle : '';

        if ($displayName !== '' && $formattedHandle !== '') {
            return "{$displayName} ({$formattedHandle})";
        }
        if ($displayName !== '') {
            return $displayName;
        }
        if ($formattedHandle !== '') {
            return $formattedHandle;
        }

        return $fallback;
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
        $viewerEmail = strtolower(trim($viewerEmail));
        if ($viewerEmail === '') {
            return [];
        }
        $following = UserFollow::where('follower_email', $viewerEmail)
            ->pluck('following_email')
            ->map(fn ($e) => strtolower((string) $e))
            ->filter()
            ->all();
        $followers = UserFollow::where('following_email', $viewerEmail)
            ->pluck('follower_email')
            ->map(fn ($e) => strtolower((string) $e))
            ->filter()
            ->all();

        $friends = array_diff(array_intersect($following, $followers), [$viewerEmail]);

        return array_flip(array_values(array_unique($friends)));
    }

    private function formatPost(
        MenfessPost $post,
        string $viewerEmail = '',
        array $avatarMap = [],
        string $viewerUid = '',
        array $authorNameMap = []
    ): array {
        $viewerEmail = strtolower(trim($viewerEmail));
        $viewerUid = trim($viewerUid);
        $ownerEmail = strtolower((string) ($post->user_email ?: $post->talkieUser?->email ?: ''));
        $linkedEmail = strtolower((string) ($post->talkieUser?->email ?? ''));
        $isOwner = $viewerEmail !== ''
            && ($ownerEmail === $viewerEmail || $linkedEmail === $viewerEmail);
        $isUserPost = $viewerEmail !== ''
            ? $isOwner
            : $post->is_user_post;
        $authorName = (! $post->is_anonymous && $ownerEmail !== '' && isset($authorNameMap[$ownerEmail]))
            ? $authorNameMap[$ownerEmail]
            : $post->author_name;

        $authorAvatarUrl = null;
        if (! $post->is_anonymous && $ownerEmail !== '') {
            $authorAvatarUrl = $avatarMap[$ownerEmail] ?? $post->talkieUser?->avatar_url;
        }

        $reposts = $post->relationLoaded('reposts')
            ? $post->reposts
            : collect();
        $friendSet = $this->friendSetFor($viewerEmail);
        $myRepost = null;
        if ($viewerEmail !== '') {
            $myRepost = $reposts->first(
                fn (MenfessRepost $row) => strtolower(trim((string) $row->user_email)) === $viewerEmail
            );
        }
        $visibleRows = $reposts->filter(
            fn (MenfessRepost $row) => $this->isRepostVisible($row, $viewerEmail, $friendSet)
        )->count();
        $legacyCount = (int) ($post->legacy_repost_count ?? 0);

        $likesCount = (int) ($post->legacy_likes_count ?? 0)
            + MenfessPostLike::where('post_id', $post->id)->count();
        $isLiked = $viewerUid !== ''
            && MenfessPostLike::where('post_id', $post->id)->where('user_id', $viewerUid)->exists();
        $isSaved = $viewerUid !== ''
            && MenfessPostSave::where('post_id', $post->id)->where('user_id', $viewerUid)->exists();

        $exposeOwnerEmail = ! $post->is_anonymous || $isOwner;

        return [
            'id' => $post->id,
            'user_email' => $exposeOwnerEmail && $ownerEmail !== '' ? $ownerEmail : null,
            'author_name' => $authorName,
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
            'likes_count' => $likesCount,
            'is_liked' => $isLiked,
            'replies_count' => $post->replies_count,
            'repost_count' => $legacyCount + $visibleRows,
            'is_reposted' => $myRepost !== null,
            'repost_privacy' => $myRepost?->privacy,
            'is_saved' => $isSaved,
            'is_user_post' => $isUserPost,
            'is_owner' => $isOwner,
            'image_path' => $post->image_path,
            'video_path' => $post->video_path,
            'music_title' => $post->music_title,
            'liked_by_text' => $post->liked_by_text,
            'hashtag' => $post->hashtag,
            'comments' => $post->relationLoaded('comments')
                ? $post->comments->map(fn (MenfessComment $c) => $this->formatComment($c, $avatarMap, $viewerEmail, $viewerUid))->values()
                : [],
        ];
    }

    private function formatComment(MenfessComment $comment, array $avatarMap = [], string $viewerEmail = '', string $viewerUid = ''): array
    {
        $email = strtolower(trim((string) ($comment->user_email ?? '')));
        $viewerEmail = strtolower(trim($viewerEmail));
        $viewerUid = trim($viewerUid);
        $avatarUrl = $email !== '' ? ($avatarMap[$email] ?? null) : null;

        $likesCount = (int) ($comment->legacy_likes_count ?? 0)
            + MenfessCommentLike::where('comment_id', $comment->id)->count();
        $isLiked = $viewerUid !== ''
            && MenfessCommentLike::where('comment_id', $comment->id)->where('user_id', $viewerUid)->exists();

        return [
            'id' => $comment->id,
            'user_email' => $comment->user_email,
            'author_name' => $comment->author_name,
            'avatar_url' => $avatarUrl,
            'time_ago' => $comment->time_ago,
            'text' => $comment->text,
            'likes_count' => $likesCount,
            'is_liked' => $isLiked,
            'avatar_initials' => $comment->avatar_initials,
            'avatar_bg_color' => $comment->avatar_bg_color,
            'reply_to_user' => $comment->reply_to_user,
            'image_path' => $comment->image_path,
            'is_owner' => $viewerEmail !== '' && $email === $viewerEmail,
            'replies' => $comment->relationLoaded('replies')
                ? $comment->replies->map(fn (MenfessComment $r) => $this->formatComment($r, $avatarMap, $viewerEmail, $viewerUid))->values()
                : [],
        ];
    }

    private function formatChatRoom(
        ChatRoom $room,
        string $viewerEmail = '',
        array $peerMap = [],
        array $friendSet = []
    ): array {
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

        $unreadCount = (int) $room->unread_count;
        if ($viewerEmail !== '') {
            $unreadCount = $room->messages->filter(function (ChatMessage $message) use ($viewerEmail) {
                $sender = strtolower(trim((string) ($message->sender_email ?? '')));

                return $sender !== '' && $sender !== $viewerEmail && $message->read_at === null;
            })->count();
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
            'unread_count' => $unreadCount,
            'last_message' => $room->last_message,
            'last_time' => $room->last_time,
            'messages' => $room->messages->map(function (ChatMessage $m) use ($viewerEmail) {
                $isMe = $m->is_me;
                if ($viewerEmail !== '') {
                    $sender = strtolower((string) ($m->sender_email ?? ''));
                    $isMe = $sender !== '' && $sender === $viewerEmail;
                }

                $payload = [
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
                    'delivery_status' => $m->read_at !== null
                        ? 'read'
                        : ($m->delivered_at !== null ? 'delivered' : 'sent'),
                ];

                if ($m->type === 'poll') {
                    $votes = $m->relationLoaded('pollVotes') ? $m->pollVotes : $m->pollVotes()->get();
                    $counts = [];
                    $myVote = null;
                    foreach ($votes as $vote) {
                        $index = (int) $vote->option_index;
                        $key = (string) $index;
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                        if ($viewerEmail !== ''
                            && strtolower(trim((string) $vote->voter_email)) === $viewerEmail) {
                            $myVote = $index;
                        }
                    }
                    $payload['poll_votes'] = (object) $counts;
                    $payload['poll_my_vote'] = $myVote;
                }

                return $payload;
            })->values(),
        ];
    }

    private function markChatMessagesDelivered($rooms, string $viewerEmail): void
    {
        if ($viewerEmail === '' || $rooms->isEmpty()) {
            return;
        }

        $roomIds = $rooms->pluck('id')->filter()->all();
        if ($roomIds === []) {
            return;
        }

        $now = now();
        $updatedIds = ChatMessage::whereIn('chat_room_id', $roomIds)
            ->whereNull('delivered_at')
            ->whereNotNull('sender_email')
            ->whereRaw('LOWER(sender_email) <> ?', [$viewerEmail])
            ->pluck('id')
            ->all();

        if ($updatedIds !== []) {
            ChatMessage::whereIn('id', $updatedIds)->update(['delivered_at' => $now]);
        }

        $updatedLookup = array_fill_keys($updatedIds, true);
        foreach ($rooms as $room) {
            foreach ($room->messages as $message) {
                if (! isset($updatedLookup[$message->id])) {
                    continue;
                }
                $message->delivered_at = $now;
            }
        }
    }
}
