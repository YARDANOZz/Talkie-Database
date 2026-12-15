@extends('admin.layouts.app')

@section('title', 'Obrolan Anonim')
@section('header', 'Manajemen Obrolan Anonim')
@section('subheader', 'Daftar ruang obrolan yang tersinkron dari ChatStore aplikasi Flutter Talkie')

@section('content')
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 border-b border-slate-200 text-xs uppercase text-slate-500">
                <tr>
                    <th class="px-6 py-3.5">Ruang Obrolan</th>
                    <th class="px-6 py-3.5">Tag &amp; Tipe</th>
                    <th class="px-6 py-3.5">Pesan Terakhir</th>
                    <th class="px-6 py-3.5">Total Pesan</th>
                    <th class="px-6 py-3.5 text-right">Aksi</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($rooms as $room)
                    <tr class="hover:bg-slate-50/70">
                        <td class="px-6 py-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-full flex items-center justify-center text-white text-xs font-bold shrink-0"
                                     style="background-color: {{ $room->avatar_color }}">
                                    {{ $room->avatar_text }}
                                </div>
                                <div>
                                    <div class="font-semibold text-slate-900">{{ $room->name }}</div>
                                    <div class="text-xs text-slate-400">{{ $room->status }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-sky-50 text-sky-700">{{ $room->tag }}</span>
                            <div class="text-[11px] text-slate-400 mt-1">{{ $room->is_anonim ? 'Anonim' : 'Teman' }}</div>
                        </td>
                        <td class="px-6 py-4 max-w-xs">
                            <div class="truncate text-slate-700">{{ $room->last_message }}</div>
                            <div class="text-[11px] text-slate-400">{{ $room->last_time }}</div>
                        </td>
                        <td class="px-6 py-4 font-semibold text-slate-700">{{ $room->messages_count }}</td>
                        <td class="px-6 py-4 text-right space-x-3">
                            <a href="{{ route('admin.chats.show', $room) }}" class="text-xs text-blue-700 font-semibold hover:underline">Buka</a>
                            <form action="{{ route('admin.chats.destroy', $room) }}" method="POST" class="inline"
                                  onsubmit="return confirm('Hapus ruang obrolan ini?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-xs text-rose-600 hover:underline">Hapus</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-6 py-8 text-center text-slate-400 text-sm">Belum ada ruang obrolan.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($rooms->hasPages())
            <div class="px-6 py-4 border-t border-slate-100">
                {{ $rooms->links() }}
            </div>
        @endif
    </div>
@endsection
