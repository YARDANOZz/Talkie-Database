<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\MenfessComment;
use App\Models\MenfessPost;
use App\Models\TalkieUser;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $stats = [
            'users' => TalkieUser::count(),
            'active_users' => TalkieUser::where('status', 'active')->count(),
            'menfess' => MenfessPost::count(),
            'published_menfess' => MenfessPost::where('status', 'published')->count(),
            'flagged_menfess' => MenfessPost::where('status', '!=', 'published')->count(),
            'comments' => MenfessComment::count(),
            'chat_rooms' => ChatRoom::count(),
            'chat_messages' => ChatMessage::count(),
            'total_likes' => (int) MenfessPost::sum('likes_count'),
        ];

        $campusBreakdown = TalkieUser::select('campus_short_name', DB::raw('count(*) as total'))
            ->groupBy('campus_short_name')
            ->orderByDesc('total')
            ->get();

        $categoryBreakdown = MenfessPost::select('category', DB::raw('count(*) as total'))
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();

        $recentPosts = MenfessPost::withCount('allComments')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get();

        $recentUsers = TalkieUser::orderByDesc('created_at')
            ->limit(6)
            ->get();

        return view('admin.dashboard', compact(
            'stats',
            'campusBreakdown',
            'categoryBreakdown',
            'recentPosts',
            'recentUsers'
        ));
    }
}
