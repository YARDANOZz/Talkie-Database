@extends('admin.layouts.app')

@section('title', 'Menfess & Moderasi')
@section('header', 'Manajemen & Moderasi Menfess')
@section('subheader', 'Pantau, publikasikan, atau moderasi postingan menfess yang tampil di aplikasi Flutter Talkie')

@section('content')
    <!-- Create Menfess -->
    <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm">
        <h2 class="text-sm font-bold text-slate-900 mb-4">Kirim Menfess Baru (Sinkron Langsung ke Flutter)</h2>
        <form action="{{ route('admin.menfess.store') }}" method="POST" class="space-y-3">
            @csrf
            <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                <input type="text" name="target_title" placeholder="Target (cth: Buat anak TI '24)"
                       class="md:col-span-2 px-3 py-2 rounded-xl border border-slate-300 text-sm outline-none focus:ring-2 focus:ring-sky-400">
                <input type="text" name="tag" placeholder="#Curhat" value="#Curhat" required
                       class="px-3 py-2 rounded-xl border border-slate-300 text-sm outline-none focus:ring-2 focus:ring-sky-400">
                <select name="category" class="px-3 py-2 rounded-xl border border-slate-300 text-sm bg-white">
                    <option value="Curhat">Curhat</option>
                    <option value="Info">Info</option>
                    <option value="Tanya">Tanya</option>
                    <option value="Event">Event</option>
                </select>
            </div>
            <textarea name="content" rows="3" required placeholder="Tulis isi menfess yang akan tampil di beranda Talkie..."
                      class="w-full px-3 py-2 rounded-xl border border-slate-300 text-sm outline-none focus:ring-2 focus:ring-sky-400"></textarea>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-4 text-xs text-slate-600">
                    <input type="hidden" name="base_type" value="Base Talkie (-Ikie!)">
                    <label class="flex items-center gap-1.5">
                        <input type="checkbox" name="is_anonymous" value="1" checked class="rounded text-sky-500">
                        Kirim sebagai Anonim
                    </label>
                    <label class="flex items-center gap-1.5">
                        <input type="checkbox" name="allow_comments" value="1" checked class="rounded text-sky-500">
                        Izinkan Komentar
                    </label>
                </div>
                <button type="submit" class="px-5 py-2 rounded-xl bg-blue-700 hover:bg-blue-800 text-white text-sm font-semibold transition">
                    Publikasikan Menfess
                </button>
            </div>
        </form>
    </div>

    <!-- Filter -->
    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
        <form method="GET" action="{{ route('admin.menfess.index') }}" class="flex flex-wrap items-center gap-3">
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari isi menfess, tag, target..."
                   class="flex-1 min-w-[200px] px-3 py-2 rounded-xl border border-slate-300 text-sm outline-none focus:ring-2 focus:ring-sky-400">
            <select name="category" class="px-3 py-2 rounded-xl border border-slate-300 text-sm bg-white">
                <option value="">Semua Kategori</option>
                @foreach ($categories as $cat)
                    <option value="{{ $cat }}" @selected(request('category') === $cat)>{{ $cat }}</option>
                @endforeach
            </select>
            <select name="status" class="px-3 py-2 rounded-xl border border-slate-300 text-sm bg-white">
                <option value="">Semua Status</option>
                <option value="published" @selected(request('status') === 'published')>Published</option>
                <option value="flagged" @selected(request('status') === 'flagged')>Flagged</option>
                <option value="hidden" @selected(request('status') === 'hidden')>Hidden</option>
            </select>
            <button type="submit" class="px-4 py-2 rounded-xl bg-slate-900 text-white text-sm font-medium">Filter</button>
            @if (request()->hasAny(['search', 'category', 'status']))
                <a href="{{ route('admin.menfess.index') }}" class="text-xs text-slate-500 hover:underline">Reset</a>
            @endif
        </form>
    </div>

    <!-- Menfess List -->
    <div class="space-y-4">
        @forelse ($posts as $post)
            <div class="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div class="space-y-1.5 flex-1">
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="px-2.5 py-0.5 rounded-full bg-sky-50 text-sky-700 font-semibold">{{ $post->tag }}</span>
                        <span class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-600">{{ $post->category }}</span>
                        <span class="text-slate-400">{{ $post->author_name }} • {{ $post->time_ago }}</span>
                    </div>
                    @if ($post->target_title)
                        <div class="text-xs font-semibold text-blue-800">{{ $post->target_title }}</div>
                    @endif
                    <p class="text-sm text-slate-800">{{ $post->content }}</p>
                    <div class="text-xs text-slate-500 pt-1 flex items-center gap-4">
                        <span>❤️ {{ $post->likes_count }}</span>
                        <span>💬 {{ $post->all_comments_count }}</span>
                        <span>🔁 {{ $post->repost_count }}</span>
                        <span class="font-mono text-[11px] text-slate-400">ID: {{ $post->id }}</span>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <form action="{{ route('admin.menfess.status', $post) }}" method="POST">
                        @csrf
                        @method('PATCH')
                        <select name="status" onchange="this.form.submit()"
                                class="text-xs font-medium px-3 py-1.5 rounded-xl border {{ $post->status === 'published' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : ($post->status === 'flagged' ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-slate-100 text-slate-600 border-slate-300') }}">
                            <option value="published" @selected($post->status === 'published')>published</option>
                            <option value="flagged" @selected($post->status === 'flagged')>flagged</option>
                            <option value="hidden" @selected($post->status === 'hidden')>hidden</option>
                        </select>
                    </form>

                    <a href="{{ route('admin.menfess.show', $post) }}"
                       class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-medium">
                        Detail
                    </a>

                    <form action="{{ route('admin.menfess.destroy', $post) }}" method="POST"
                          onsubmit="return confirm('Hapus menfess ini?')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="px-3 py-1.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-medium">
                            Hapus
                        </button>
                    </form>
                </div>
            </div>
        @empty
            <div class="bg-white rounded-2xl p-8 text-center text-slate-400 text-sm border border-slate-200">
                Belum ada postingan menfess.
            </div>
        @endforelse
    </div>

    @if ($posts->hasPages())
        <div>{{ $posts->links() }}</div>
    @endif
@endsection
