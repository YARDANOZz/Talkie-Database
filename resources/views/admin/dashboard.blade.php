@extends('admin.layouts.app')

@section('title', 'Overview')
@section('header', 'Overview Database Talkie')
@section('subheader', 'Ringkasan aktivitas pengguna kampus, menfess, komentar, dan obrolan anonim')

@section('content')
    <!-- KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
        <div class="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm">
            <div class="text-xs font-medium text-slate-500">Total Mahasiswa Kampus</div>
            <div class="mt-2 flex items-baseline justify-between">
                <span class="text-3xl font-bold text-slate-900">{{ $stats['users'] }}</span>
                <span class="text-xs px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 font-medium">{{ $stats['active_users'] }} aktif</span>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm">
            <div class="text-xs font-medium text-slate-500">Total Menfess</div>
            <div class="mt-2 flex items-baseline justify-between">
                <span class="text-3xl font-bold text-slate-900">{{ $stats['menfess'] }}</span>
                <span class="text-xs px-2 py-0.5 rounded-full bg-sky-50 text-sky-700 font-medium">{{ $stats['published_menfess'] }} tayang</span>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm">
            <div class="text-xs font-medium text-slate-500">Komentar &amp; Likes</div>
            <div class="mt-2 flex items-baseline justify-between">
                <span class="text-3xl font-bold text-slate-900">{{ $stats['comments'] }}</span>
                <span class="text-xs px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 font-medium">{{ $stats['total_likes'] }} likes</span>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm">
            <div class="text-xs font-medium text-slate-500">Ruang Obrolan Anonim</div>
            <div class="mt-2 flex items-baseline justify-between">
                <span class="text-3xl font-bold text-slate-900">{{ $stats['chat_rooms'] }}</span>
                <span class="text-xs px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 font-medium">{{ $stats['chat_messages'] }} pesan</span>
            </div>
        </div>
    </div>

    <!-- Breakdown & API Bridge -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm">
            <h2 class="font-bold text-slate-900 text-sm mb-4">Distribusi Kampus</h2>
            <div class="space-y-3">
                @forelse ($campusBreakdown as $campus)
                    @php
                        $pct = $stats['users'] > 0 ? round(($campus->total / $stats['users']) * 100) : 0;
                    @endphp
                    <div>
                        <div class="flex justify-between text-xs mb-1">
                            <span class="font-medium text-slate-700">{{ $campus->campus_short_name }}</span>
                            <span class="text-slate-500">{{ $campus->total }} akun ({{ $pct }}%)</span>
                        </div>
                        <div class="w-full h-2 rounded-full bg-slate-100 overflow-hidden">
                            <div class="h-full bg-sky-500 rounded-full" style="width: {{ $pct }}%"></div>
                        </div>
                    </div>
                @empty
                    <p class="text-xs text-slate-400">Belum ada data kampus.</p>
                @endforelse
            </div>
        </div>

        <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm">
            <h2 class="font-bold text-slate-900 text-sm mb-4">Kategori Menfess</h2>
            <div class="space-y-3">
                @forelse ($categoryBreakdown as $cat)
                    @php
                        $pct = $stats['menfess'] > 0 ? round(($cat->total / $stats['menfess']) * 100) : 0;
                    @endphp
                    <div>
                        <div class="flex justify-between text-xs mb-1">
                            <span class="font-medium text-slate-700">{{ $cat->category }}</span>
                            <span class="text-slate-500">{{ $cat->total }} post ({{ $pct }}%)</span>
                        </div>
                        <div class="w-full h-2 rounded-full bg-slate-100 overflow-hidden">
                            <div class="h-full bg-blue-700 rounded-full" style="width: {{ $pct }}%"></div>
                        </div>
                    </div>
                @empty
                    <p class="text-xs text-slate-400">Belum ada menfess.</p>
                @endforelse
            </div>
        </div>

        <div class="bg-slate-900 text-slate-100 rounded-2xl p-6 shadow-sm">
            <h2 class="font-bold text-white text-sm mb-2">Koneksi Flutter Talkie</h2>
            <p class="text-xs text-slate-400 mb-4">Project Flutter <code class="text-sky-300">D:\laragon\www\Talkie</code> terhubung ke endpoint API berikut:</p>
            <div class="space-y-2 text-xs font-mono">
                <div class="px-3 py-2 rounded-lg bg-slate-800 text-sky-300 truncate">GET /api/menfess</div>
                <div class="px-3 py-2 rounded-lg bg-slate-800 text-sky-300 truncate">POST /api/menfess</div>
                <div class="px-3 py-2 rounded-lg bg-slate-800 text-sky-300 truncate">POST /api/users/sync</div>
                <div class="px-3 py-2 rounded-lg bg-slate-800 text-sky-300 truncate">GET /api/chats</div>
            </div>
        </div>
    </div>

    <!-- Recent tables -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
                <h2 class="font-bold text-sm text-slate-900">Menfess Terbaru</h2>
                <a href="{{ route('admin.menfess.index') }}" class="text-xs text-blue-700 font-medium hover:underline">Lihat semua</a>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($recentPosts as $post)
                    <a href="{{ route('admin.menfess.show', $post) }}" class="block px-6 py-3.5 hover:bg-slate-50 transition">
                        <div class="flex items-center justify-between gap-2 mb-1">
                            <span class="text-xs font-semibold text-blue-700">{{ $post->tag }}</span>
                            <span class="text-[11px] px-2 py-0.5 rounded-full {{ $post->status === 'published' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700' }}">
                                {{ $post->status }}
                            </span>
                        </div>
                        <p class="text-sm text-slate-800 line-clamp-2">{{ $post->content }}</p>
                        <div class="mt-1.5 text-xs text-slate-400">
                            {{ $post->likes_count }} suka • {{ $post->all_comments_count }} komentar • {{ $post->time_ago }}
                        </div>
                    </a>
                @empty
                    <div class="p-6 text-xs text-slate-400">Belum ada postingan menfess.</div>
                @endforelse
            </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
                <h2 class="font-bold text-sm text-slate-900">Mahasiswa Terbaru</h2>
                <a href="{{ route('admin.users.index') }}" class="text-xs text-blue-700 font-medium hover:underline">Lihat semua</a>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($recentUsers as $user)
                    <div class="px-6 py-3.5 flex items-center justify-between">
                        <div>
                            <div class="text-sm font-medium text-slate-900">{{ $user->email }}</div>
                            <div class="text-xs text-slate-500">{{ $user->role_label }} • NIM {{ $user->nim_masked }}</div>
                        </div>
                        <span class="text-[11px] px-2.5 py-1 rounded-full font-medium {{ $user->status === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' }}">
                            {{ $user->status }}
                        </span>
                    </div>
                @empty
                    <div class="p-6 text-xs text-slate-400">Belum ada pengguna kampus.</div>
                @endforelse
            </div>
        </div>
    </div>
@endsection
