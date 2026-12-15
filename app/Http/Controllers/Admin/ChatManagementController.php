<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ChatManagementController extends Controller
{
    public function index(): View
    {
        $rooms = ChatRoom::withCount('messages')
            ->orderByDesc('updated_at')
            ->paginate(12);

        return view('admin.chats.index', compact('rooms'));
    }

    public function show(ChatRoom $chat): View
    {
        $chat->load('messages');

        return view('admin.chats.show', compact('chat'));
    }

    public function sendMessage(Request $request, ChatRoom $chat): RedirectResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string'],
        ]);

        $timeStr = now()->format('H:i');

        ChatMessage::create([
            'id' => 'msg_' . round(microtime(true) * 1000),
            'chat_room_id' => $chat->id,
            'is_me' => false,
            'text' => $validated['text'],
            'time' => $timeStr,
            'type' => 'text',
        ]);

        $chat->update([
            'last_message' => $validated['text'],
            'last_time' => $timeStr,
            'unread_count' => $chat->unread_count + 1,
        ]);

        return back()->with('success', 'Pesan berhasil dikirim ke ruang obrolan.');
    }

    public function destroy(ChatRoom $chat): RedirectResponse
    {
        $chat->delete();

        return redirect()->route('admin.chats.index')->with('success', 'Ruang obrolan berhasil dihapus.');
    }

    public function destroyMessage(ChatMessage $message): RedirectResponse
    {
        $room = $message->chatRoom;
        $message->delete();

        if ($room) {
            $latest = $room->messages()->latest('created_at')->first();
            $room->update([
                'last_message' => $latest?->text ?? 'Belum ada pesan',
                'last_time' => $latest?->time ?? '-',
            ]);
        }

        return back()->with('success', 'Pesan berhasil dihapus.');
    }
}
