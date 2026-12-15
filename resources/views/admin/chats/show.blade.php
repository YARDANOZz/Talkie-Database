@extends('admin.layouts.app')

@section('title', 'Detail Obrolan')
@section('header', 'Obrolan: ' . $chat->name)
@section('subheader', $chat->status)

@section('content')
    <div>
        <a href="{{ route('admin.chats.index') }}" class="text-xs text-blue-700 hover:underline font-medium">← Kembali ke Daftar Obrolan</a>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="p-6 space-y-3 bg-slate-50 min-h-[260px]">
            @forelse ($chat->messages as $msg)
                <div class="flex {{ $msg->is_me ? 'justify-end' : 'justify-start' }}">
                    <div class="max-w-md rounded-2xl px-4 py-2.5 text-sm shadow-sm {{ $msg->is_me ? 'bg-blue-700 text-white' : 'bg-white text-slate-800 border border-slate-200' }}">
                        <div class="flex items-center justify-between gap-4 mb-1 text-[11px] opacity-75">
                            <span>{{ $msg->is_me ? 'Pengguna App' : $chat->name }} • {{ $msg->type }}</span>
                            <span>{{ $msg->time }}</span>
                        </div>
                        <p>{{ $msg->text }}</p>
                        @if ($msg->file_name)
                            <div class="mt-1 text-xs underline">{{ $msg->file_name }} ({{ $msg->file_size }})</div>
                        @endif
                        <form action="{{ route('admin.chats.message.destroy', $msg) }}" method="POST" class="mt-1.5 text-right">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-[10px] opacity-70 hover:opacity-100 underline">Hapus pesan</button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="text-center text-xs text-slate-400 py-10">Belum ada pesan dalam obrolan ini.</div>
            @endforelse
        </div>

        <form action="{{ route('admin.chats.send', $chat) }}" method="POST" class="p-4 bg-white border-t border-slate-200 flex gap-3">
            @csrf
            <input type="text" name="text" required placeholder="Kirim balasan ke ruang obrolan ini..."
                   class="flex-1 px-4 py-2.5 rounded-xl border border-slate-300 text-sm outline-none focus:ring-2 focus:ring-sky-400">
            <button type="submit" class="px-5 py-2.5 rounded-xl bg-blue-700 hover:bg-blue-800 text-white text-sm font-semibold transition">
                Kirim Pesan
            </button>
        </form>
    </div>
@endsection
