@extends('admin.layouts.app')

@section('title', 'Detail Menfess')
@section('header', 'Detail & Moderasi Komentar Menfess')
@section('subheader', 'ID: ' . $menfess->id)

@section('content')
    <div>
        <a href="{{ route('admin.menfess.index') }}" class="text-xs text-blue-700 hover:underline font-medium">← Kembali ke Daftar Menfess</a>
    </div>

    <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <span class="px-2.5 py-1 rounded-full bg-sky-50 text-sky-700 text-xs font-semibold">{{ $menfess->tag }}</span>
                <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 text-xs">{{ $menfess->base_type }}</span>
                <span class="text-xs text-slate-500">{{ $menfess->author_name }} • {{ $menfess->time_ago }}</span>
            </div>

            <div class="flex items-center gap-2">
                <form action="{{ route('admin.menfess.toggle-comments', $menfess) }}" method="POST">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="px-3 py-1.5 rounded-xl border border-slate-300 text-xs font-medium hover:bg-slate-50">
                        {{ $menfess->allow_comments ? 'Komentar: Aktif' : 'Komentar: Nonaktif' }}
                    </button>
                </form>

                <form action="{{ route('admin.menfess.status', $menfess) }}" method="POST">
                    @csrf
                    @method('PATCH')
                    <select name="status" onchange="this.form.submit()" class="text-xs font-medium px-3 py-1.5 rounded-xl border border-slate-300 bg-white">
                        <option value="published" @selected($menfess->status === 'published')>published</option>
                        <option value="flagged" @selected($menfess->status === 'flagged')>flagged</option>
                        <option value="hidden" @selected($menfess->status === 'hidden')>hidden</option>
                    </select>
                </form>
            </div>
        </div>

        @if ($menfess->target_title)
            <div class="text-sm font-bold text-blue-900">{{ $menfess->target_title }}</div>
        @endif

        <p class="text-slate-800 text-base leading-relaxed">{{ $menfess->content }}</p>

        <div class="pt-3 border-t border-slate-100 flex items-center gap-6 text-xs text-slate-500">
            <span>❤️ {{ $menfess->likes_count }} Suka</span>
            <span>🔁 {{ $menfess->repost_count }} Repost</span>
            <span>💬 {{ $menfess->replies_count }} Komentar</span>
            @if ($menfess->talkieUser)
                <span>Akun Pengirim: <strong>{{ $menfess->talkieUser->email }}</strong></span>
            @endif
        </div>
    </div>

    <!-- Comments & Replies -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 font-bold text-sm text-slate-900">
            Komentar &amp; Balasan ({{ $menfess->comments->count() }})
        </div>
        <div class="divide-y divide-slate-100">
            @forelse ($menfess->comments as $comment)
                <div class="p-6 space-y-3">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <div class="text-sm font-semibold text-slate-900">{{ $comment->author_name }}</div>
                            <div class="text-xs text-slate-400">{{ $comment->time_ago }} • ❤️ {{ $comment->likes_count }}</div>
                            <p class="mt-1 text-sm text-slate-700">{{ $comment->text }}</p>
                        </div>
                        <form action="{{ route('admin.comments.destroy', $comment) }}" method="POST"
                              onsubmit="return confirm('Hapus komentar ini?')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-xs text-rose-600 hover:underline">Hapus</button>
                        </form>
                    </div>

                    @if ($comment->replies->isNotEmpty())
                        <div class="ml-6 pl-4 border-l-2 border-slate-200 space-y-2.5">
                            @foreach ($comment->replies as $reply)
                                <div class="flex items-start justify-between gap-3 bg-slate-50 rounded-xl p-3">
                                    <div>
                                        <div class="text-xs font-semibold text-slate-900">
                                            {{ $reply->author_name }}
                                            @if ($reply->reply_to_user)
                                                <span class="text-slate-400 font-normal">→ {{ $reply->reply_to_user }}</span>
                                            @endif
                                        </div>
                                        <p class="text-xs text-slate-700 mt-1">{{ $reply->text }}</p>
                                    </div>
                                    <form action="{{ route('admin.comments.destroy', $reply) }}" method="POST"
                                          onsubmit="return confirm('Hapus balasan ini?')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="text-[11px] text-rose-600 hover:underline">Hapus</button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                <div class="p-6 text-xs text-slate-400">Belum ada komentar pada menfess ini.</div>
            @endforelse
        </div>
    </div>
@endsection
