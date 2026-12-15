<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\MenfessComment;
use App\Models\MenfessPost;
use App\Models\TalkieUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function getUsers(Request $request): JsonResponse
    {
        $excludeEmail = strtolower(trim((string) $request->query('exclude_email', '')));

        $query = TalkieUser::where('status', 'active')->orderByDesc('last_seen_at');
        if ($excludeEmail !== '') {
            $query->where('email', '!=', $excludeEmail);
        }

        $users = $query->get()->map(fn (TalkieUser $u) => [
            'id' => $u->id,
            'email' => $u->email,
            'handle' => $u->handle,
            'display_name' => $u->display_name,
            'bio' => $u->bio,
            'avatar_url' => $u->avatar_url,
            'campus_short_name' => $u->campus_short_name,
            'campus_full_name' => $u->campus_full_name,
            'angkatan' => $u->angkatan,
            'role_label' => $u->role_label,
        ]);

        return response()->json(['data' => $users]);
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

        return response()->json(['user' => $user]);
    }

    public function syncUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'firebase_uid' => ['nullable', 'string', 'max:191'],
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

        $email = strtolower(trim($validated['email']));
        $shortName = $validated['campus_short_name'] ?? 'Unimal';
        $angkatan = $validated['angkatan'] ?? '25';

        $existing = TalkieUser::where('email', $email)->first();
        if ($existing) {
            $existing->update([
                'firebase_uid' => $validated['firebase_uid'] ?? $existing->firebase_uid,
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
                'email' => $email,
                'firebase_uid' => $validated['firebase_uid'] ?? null,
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

        return response()->json([
            'status' => 'synced',
            'user' => $user,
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

        return response()->json([
            'status' => 'updated',
            'user' => $user->fresh(),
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
            $avatarUrl = '/uploads/avatars/' . $filename;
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
            $avatarUrl = '/uploads/avatars/' . $filename;
        } else {
            return response()->json(['message' => 'File foto profil wajib dikirim.'], 422);
        }

        // Hapus file avatar lama jika tersimpan lokal
        if ($user->avatar_url && str_starts_with($user->avatar_url, '/uploads/avatars/')) {
            $oldPath = public_path(ltrim($user->avatar_url, '/'));
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $user->avatar_url = $avatarUrl;
        $user->last_seen_at = now();
        $user->save();

        return response()->json([
            'status' => 'ok',
            'avatar_url' => $avatarUrl,
            'user' => $user->fresh(),
        ]);
    }

    public function getMenfess(Request $request): JsonResponse
    {
        $viewerEmail = strtolower(trim((string) $request->query('viewer_email', '')));

        $posts = MenfessPost::where('status', 'published')
            ->with(['talkieUser', 'comments.replies'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (MenfessPost $post) => $this->formatPost($post, $viewerEmail));

        return response()->json([
            'data' => $posts,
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

        return response()->json([
            'data' => $this->formatPost($post, $viewerEmail),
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

        return response()->json([
            'status' => 'created',
            'data' => $this->formatPost($post, $userEmail ?? ''),
        ], 201);
    }

    public function toggleLike(Request $request, string $id): JsonResponse
    {
        $post = MenfessPost::find($id);
        if (! $post) {
            return response()->json(['message' => 'Menfess not found'], 404);
        }

        if ($request->has('is_liked') && $request->has('likes_count')) {
            $post->is_liked = (bool) $request->boolean('is_liked');
            $post->likes_count = max(0, (int) $request->integer('likes_count'));
        } else {
            $post->is_liked = ! $post->is_liked;
            $post->likes_count = $post->is_liked ? $post->likes_count + 1 : max(0, $post->likes_count - 1);
        }
        $post->save();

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

        return response()->json([
            'status' => 'created',
            'data' => $this->formatComment($comment),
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

        $rooms = $query->get()
            ->map(fn (ChatRoom $room) => $this->formatChatRoom($room, $viewerEmail));

        return response()->json(['data' => $rooms]);
    }

    public function showChat(Request $request, string $chatId): JsonResponse
    {
        $viewerEmail = strtolower(trim((string) $request->query('viewer_email', '')));
        $room = ChatRoom::with('messages')->find($chatId);
        if (! $room) {
            return response()->json(['message' => 'Chat room not found'], 404);
        }

        return response()->json([
            'data' => $this->formatChatRoom($room, $viewerEmail),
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

        $room = ChatRoom::updateOrCreate(
            ['id' => $roomId],
            [
                'creator_email' => $creatorEmail,
                'recipient_email' => $recipientEmail,
                'name' => $validated['name'],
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

        return response()->json(['status' => 'created', 'id' => $room->id], 201);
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

    private function formatPost(MenfessPost $post, string $viewerEmail = ''): array
    {
        $ownerEmail = strtolower((string) ($post->user_email ?: $post->talkieUser?->email ?: ''));
        $isUserPost = $viewerEmail !== ''
            ? ($ownerEmail !== '' && $ownerEmail === $viewerEmail)
            : $post->is_user_post;

        return [
            'id' => $post->id,
            'user_email' => $ownerEmail !== '' ? $ownerEmail : null,
            'author_name' => $post->author_name,
            'author_handle' => $post->author_handle,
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
            'comments' => $post->comments->map(fn (MenfessComment $c) => $this->formatComment($c))->values(),
        ];
    }

    private function formatComment(MenfessComment $comment): array
    {
        return [
            'id' => $comment->id,
            'user_email' => $comment->user_email,
            'author_name' => $comment->author_name,
            'time_ago' => $comment->time_ago,
            'text' => $comment->text,
            'likes_count' => $comment->likes_count,
            'is_liked' => $comment->is_liked,
            'avatar_initials' => $comment->avatar_initials,
            'avatar_bg_color' => $comment->avatar_bg_color,
            'reply_to_user' => $comment->reply_to_user,
            'image_path' => $comment->image_path,
            'replies' => $comment->relationLoaded('replies')
                ? $comment->replies->map(fn (MenfessComment $r) => $this->formatComment($r))->values()
                : [],
        ];
    }

    private function formatChatRoom(ChatRoom $room, string $viewerEmail = ''): array
    {
        $lastMessage = $room->messages->last();
        $hasForeignUnread = $viewerEmail !== ''
            && $lastMessage !== null
            && strtolower((string) ($lastMessage->sender_email ?? '')) !== $viewerEmail;

        return [
            'id' => $room->id,
            'creator_email' => $room->creator_email,
            'recipient_email' => $room->recipient_email,
            'name' => $room->name,
            'tag' => $room->tag,
            'tag_color' => $room->tag_color,
            'avatar_text' => $room->avatar_text,
            'avatar_color' => $room->avatar_color,
            'status' => $room->status,
            'has_megaphone' => $room->has_megaphone,
            'has_online_dot' => $room->has_online_dot,
            'is_anonim' => $room->is_anonim,
            'is_teman' => $room->is_teman,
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
