@extends('admin.layouts.app')

@section('title', 'Edit Pengguna')
@section('header', 'Edit Akun Pengguna')
@section('subheader', $user->email)

@section('content')
    <div>
        <a href="{{ route('admin.users.index') }}" class="text-xs text-blue-700 hover:underline font-medium">← Kembali ke Daftar Pengguna</a>
    </div>

    <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm max-w-3xl">
        <form action="{{ route('admin.users.update', $user) }}" method="POST" enctype="multipart/form-data" class="space-y-5">
            @csrf
            @method('PUT')

            <!-- Avatar Preview & Upload -->
            <div class="flex items-center gap-5 pb-5 border-b border-slate-100">
                @if ($user->avatar_url)
                    <img src="{{ $user->avatar_url }}" alt="Avatar"
                         class="w-20 h-20 rounded-full object-cover border-2 border-sky-400">
                @else
                    <div class="w-20 h-20 rounded-full bg-sky-500 text-white flex items-center justify-center font-bold text-xl">
                        {{ strtoupper(substr($user->display_name ?: $user->email, 0, 2)) }}
                    </div>
                @endif
                <div class="space-y-2">
                    <label class="block text-xs font-semibold text-slate-700">Foto Profil</label>
                    <input type="file" name="avatar" accept="image/*"
                           class="block text-xs text-slate-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-sky-50 file:text-sky-700 hover:file:bg-sky-100">
                    @if ($user->avatar_url)
                        <label class="inline-flex items-center gap-1.5 text-xs text-rose-600 cursor-pointer">
                            <input type="checkbox" name="remove_avatar" value="1" class="rounded border-slate-300">
                            Hapus foto profil saat ini
                        </label>
                    @endif
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Tampilan</label>
                    <input type="text" name="display_name" value="{{ old('display_name', $user->display_name) }}"
                           placeholder="Nama tampilan pengguna"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Username / Handle</label>
                    <input type="text" name="handle" value="{{ old('handle', $user->handle) }}"
                           placeholder="@username"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Email Kampus</label>
                    <input type="email" name="email" value="{{ old('email', $user->email) }}" required
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Status Akun</label>
                    <select name="status" class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm bg-white">
                        <option value="active" @selected(old('status', $user->status) === 'active')>active</option>
                        <option value="suspended" @selected(old('status', $user->status) === 'suspended')>suspended</option>
                        <option value="banned" @selected(old('status', $user->status) === 'banned')>banned</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Singkatan Kampus</label>
                    <input type="text" name="campus_short_name" value="{{ old('campus_short_name', $user->campus_short_name) }}" required
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Lengkap Kampus</label>
                    <input type="text" name="campus_full_name" value="{{ old('campus_full_name', $user->campus_full_name) }}" required
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Angkatan</label>
                    <input type="text" name="angkatan" value="{{ old('angkatan', $user->angkatan) }}" required
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">NIM Masked</label>
                    <input type="text" name="nim_masked" value="{{ old('nim_masked', $user->nim_masked) }}"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm font-mono focus:ring-2 focus:ring-sky-400 outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Bio / Status Mahasiswa</label>
                <textarea name="bio" rows="3" maxlength="255"
                          class="w-full px-3.5 py-2.5 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-sky-400 outline-none">{{ old('bio', $user->bio) }}</textarea>
            </div>

            <div class="flex items-center justify-end gap-3 pt-2">
                <a href="{{ route('admin.users.index') }}"
                   class="px-4 py-2.5 rounded-xl border border-slate-300 text-sm font-medium text-slate-700 hover:bg-slate-50">
                    Batal
                </a>
                <button type="submit"
                        class="px-5 py-2.5 rounded-xl bg-blue-700 hover:bg-blue-800 text-white text-sm font-semibold transition">
                    Simpan Perubahan
                </button>
            </div>
        </form>
    </div>
@endsection
