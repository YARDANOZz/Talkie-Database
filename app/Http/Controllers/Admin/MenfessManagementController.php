<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MenfessComment;
use App\Models\MenfessPost;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MenfessManagementController extends Controller
{
    public function index(Request $request): View
    {
        $query = MenfessPost::withCount('allComments')->orderByDesc('created_at');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('content', 'like', "%{$search}%")
                    ->orWhere('target_title', 'like', "%{$search}%")
                    ->orWhere('tag', 'like', "%{$search}%")
                    ->orWhere('author_name', 'like', "%{$search}%");
            });
        }

        if ($category = trim((string) $request->query('category', ''))) {
            $query->where('category', $category);
        }

        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }

        $posts = $query->paginate(10)->withQueryString();
        $categories = MenfessPost::select('category')->distinct()->orderBy('category')->pluck('category');

        return view('admin.menfess.index', compact('posts', 'categories'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'target_title' => ['nullable', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'tag' => ['required', 'string', 'max:100'],
            'category' => ['required', 'string', 'max:100'],
            'base_type' => ['required', 'string', 'max:100'],
            'is_anonymous' => ['nullable', 'boolean'],
            'allow_comments' => ['nullable', 'boolean'],
        ]);

        $isAnonymous = $request->boolean('is_anonymous', true);
        $tag = str_starts_with($validated['tag'], '#') ? $validated['tag'] : "#{$validated['tag']}";
        $targetTitle = ! empty($validated['target_title'])
            ? (str_starts_with($validated['target_title'], '[Ikie]') ? $validated['target_title'] : "[Ikie] {$validated['target_title']}")
            : null;

        MenfessPost::create([
            'id' => 'menfess_' . round(microtime(true) * 1000),
            'author_name' => $isAnonymous ? 'Dikirim secara Anonim' : 'Admin Talkie Official',
            'author_handle' => 'Baru saja • [' . $validated['base_type'] . ']',
            'time_ago' => 'Baru saja',
            'target_title' => $targetTitle,
            'content' => $validated['content'],
            'tag' => $tag,
            'category' => $validated['category'],
            'base_type' => $validated['base_type'],
            'is_anonymous' => $isAnonymous,
            'allow_comments' => $request->boolean('allow_comments', true),
            'is_user_post' => false,
            'status' => 'published',
        ]);

        return back()->with('success', 'Menfess baru berhasil dipublikasikan ke database Talkie.');
    }

    public function show(MenfessPost $menfess): View
    {
        $menfess->load(['talkieUser', 'comments.replies']);

        return view('admin.menfess.show', compact('menfess'));
    }

    public function updateStatus(Request $request, MenfessPost $menfess): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:published,flagged,hidden'],
        ]);

        $menfess->update(['status' => $validated['status']]);

        return back()->with('success', 'Status moderasi menfess diperbarui.');
    }

    public function toggleComments(MenfessPost $menfess): RedirectResponse
    {
        $menfess->update(['allow_comments' => ! $menfess->allow_comments]);

        return back()->with('success', 'Pengaturan komentar diperbarui.');
    }

    public function destroy(MenfessPost $menfess): RedirectResponse
    {
        $menfess->delete();

        return redirect()->route('admin.menfess.index')->with('success', 'Menfess berhasil dihapus.');
    }

    public function destroyComment(MenfessComment $comment): RedirectResponse
    {
        $post = $comment->post;
        MenfessComment::where('parent_id', $comment->id)->delete();
        $comment->delete();

        if ($post) {
            $post->update(['replies_count' => $post->allComments()->count()]);
        }

        return back()->with('success', 'Komentar berhasil dihapus.');
    }
}
