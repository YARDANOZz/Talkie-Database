@extends('admin.layouts.app')

@section('title', 'Pengguna Kampus')
@section('header', 'Manajemen Pengguna Kampus')
@section('subheader', 'Daftar mahasiswa terverifikasi email kampus (.ac.id) yang tersinkron dari Flutter Talkie')

@section('content')
    <!-- Add User Form -->
    <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm">
        <h2 class="text-sm font-bold text-slate-900 mb-4">Tambah Pengguna Kampus Manual</h2>
        <form action="{{ route('admin.users.store') }}" method="POST" class="grid grid-cols-1 md:grid-cols-6 gap-3">
            @csrf
            <input type="email" name="email" placeholder="nama.250121021@unimal.ac.id" required
                   class="md:col-span-2 px-3 py-2 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
            <input type="text" name="display_name" placeholder="Nama Tampilan"
                   class="px-3 py-2 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
            <input type="text" name="handle" placeholder="Username (tanpa @)"
                   class="px-3 py-2 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
            <input type="text" name="campus_short_name" placeholder="Kampus (Unimal)" required
                   class="px-3 py-2 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
            <input type="text" name="campus_full_name" placeholder="Nama Lengkap Kampus" required
                   class="md:col-span-2 px-3 py-2 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
            <input type="text" name="angkatan" placeholder="Angkatan (25)" value="25" required
                   class="px-3 py-2 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
            <input type="text" name="bio" placeholder="Bio singkat (opsional)"
                   class="md:col-span-2 px-3 py-2 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
            <button type="submit"
                    class="px-4 py-2 rounded-xl bg-blue-700 hover:bg-blue-800 text-white text-sm font-semibold transition">
                Tambah Akun
            </button>
        </form>
    </div>

    <!-- Filter & Search -->
    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
        <form method="GET" action="{{ route('admin.users.index') }}" class="flex flex-wrap items-center gap-3">
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari email, handle, nama, kampus..."
                   class="flex-1 min-w-[200px] px-3 py-2 rounded-xl border border-slate-300 text-sm outline-none focus:ring-2 focus:ring-sky-400">
            <select name="campus" class="px-3 py-2 rounded-xl border border-slate-300 text-sm bg-white">
                <option value="">Semua Kampus</option>
                @foreach ($campuses as $campus)
                    <option value="{{ $campus }}" @selected(request('campus') === $campus)>{{ $campus }}</option>
                @endforeach
            </select>
            <select name="status" class="px-3 py-2 rounded-xl border border-slate-300 text-sm bg-white">
                <option value="">Semua Status</option>
                <option value="active" @selected(request('status') === 'active')>Active</option>
                <option value="suspended" @selected(request('status') === 'suspended')>Suspended</option>
                <option value="banned" @selected(request('status') === 'banned')>Banned</option>
            </select>
            <button type="submit" class="px-4 py-2 rounded-xl bg-slate-900 text-white text-sm font-medium hover:bg-slate-800">
                Filter
            </button>
            @if (request()->hasAny(['search', 'campus', 'status']))
                <a href="{{ route('admin.users.index') }}" class="text-xs text-slate-500 hover:underline">Reset</a>
            @endif
        </form>
    </div>

    <!-- Table -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 border-b border-slate-200 text-xs uppercase text-slate-500">
                <tr>
                    <th class="px-6 py-3.5">Pengguna &amp; Profil</th>
                    <th class="px-6 py-3.5">Kampus &amp; Role</th>
                    <th class="px-6 py-3.5">NIM Masked</th>
                    <th class="px-6 py-3.5">Menfess</th>
                    <th class="px-6 py-3.5">Status</th>
                    <th class="px-6 py-3.5 text-right">Aksi</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($users as $user)
                    <tr class="hover:bg-slate-50/70">
                        <td class="px-6 py-4">
                            <div class="flex items-center gap-3">
                                @if ($user->avatar_url)
                                    <img src="{{ $user->avatar_url }}" alt="Avatar"
                                         class="w-10 h-10 rounded-full object-cover border border-slate-200 shrink-0">
                                @else
                                    <div class="w-10 h-10 rounded-full bg-sky-500 text-white flex items-center justify-center font-bold text-xs shrink-0">
                                        {{ strtoupper(substr($user->display_name ?: $user->email, 0, 2)) }}
                                    </div>
                                @endif
                                <div>
                                    <div class="font-semibold text-slate-900">
                                        {{ $user->display_name ?? explode('@', $user->email)[0] }}
                                        @if ($user->handle)
                                            <span class="text-xs font-normal text-sky-600">{{ $user->handle }}</span>
                                        @endif
                                    </div>
                                    <div class="text-xs text-slate-500">{{ $user->email }}</div>
                                    @if ($user->bio)
                                        <div class="text-[11px] text-slate-400 truncate max-w-xs mt-0.5">{{ $user->bio }}</div>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            <div class="font-medium text-slate-800">{{ $user->role_label }}</div>
                            <div class="text-xs text-slate-500">{{ $user->campus_full_name }}</div>
                        </td>
                        <td class="px-6 py-4 font-mono text-xs text-slate-600">{{ $user->nim_masked }}</td>
                        <td class="px-6 py-4 text-slate-700">{{ $user->menfess_posts_count }}</td>
                        <td class="px-6 py-4">
                            <form action="{{ route('admin.users.status', $user) }}" method="POST">
                                @csrf
                                @method('PATCH')
                                <select name="status" onchange="this.form.submit()"
                                        class="text-xs font-medium px-2.5 py-1 rounded-full border {{ $user->status === 'active' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : ($user->status === 'suspended' ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-rose-50 text-rose-700 border-rose-200') }}">
                                    <option value="active" @selected($user->status === 'active')>active</option>
                                    <option value="suspended" @selected($user->status === 'suspended')>suspended</option>
                                    <option value="banned" @selected($user->status === 'banned')>banned</option>
                                </select>
                            </form>
                        </td>
                        <td class="px-6 py-4 text-right space-x-3 whitespace-nowrap">
                            <a href="{{ route('admin.users.edit', $user) }}"
                               class="text-xs text-blue-700 hover:text-blue-900 font-semibold">
                                Edit
                            </a>
                            <form action="{{ route('admin.users.destroy', $user) }}" method="POST" class="inline"
                                  onsubmit="return confirm('Hapus pengguna {{ $user->email }}?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-xs text-rose-600 hover:text-rose-800 font-medium">
                                    Hapus
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-6 py-8 text-center text-slate-400 text-sm">Tidak ada pengguna ditemukan.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($users->hasPages())
            <div class="px-6 py-4 border-t border-slate-100">
                {{ $users->links() }}
            </div>
        @endif
    </div>
@endsection
