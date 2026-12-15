<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TalkieUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserManagementController extends Controller
{
    public function index(Request $request): View
    {
        $query = TalkieUser::withCount('menfessPosts')->orderByDesc('created_at');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('handle', 'like', "%{$search}%")
                    ->orWhere('display_name', 'like', "%{$search}%")
                    ->orWhere('campus_short_name', 'like', "%{$search}%");
            });
        }

        if ($campus = trim((string) $request->query('campus', ''))) {
            $query->where('campus_short_name', $campus);
        }

        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }

        $users = $query->paginate(12)->withQueryString();
        $campuses = TalkieUser::select('campus_short_name')
            ->distinct()
            ->orderBy('campus_short_name')
            ->pluck('campus_short_name');

        return view('admin.users.index', compact('users', 'campuses'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'unique:talkie_users,email'],
            'handle' => ['nullable', 'string', 'max:100'],
            'display_name' => ['nullable', 'string', 'max:150'],
            'bio' => ['nullable', 'string', 'max:255'],
            'campus_short_name' => ['required', 'string', 'max:50'],
            'campus_full_name' => ['required', 'string', 'max:191'],
            'angkatan' => ['required', 'string', 'max:10'],
            'nim_masked' => ['nullable', 'string', 'max:30'],
        ]);

        $nimMasked = $validated['nim_masked'] ?: "{$validated['angkatan']}0121***";
        $rawHandle = ltrim(trim((string) ($validated['handle'] ?? '')), '@');
        $cleanHandle = $rawHandle !== '' ? '@' . $rawHandle : null;

        TalkieUser::create([
            'email' => strtolower(trim($validated['email'])),
            'handle' => $cleanHandle,
            'display_name' => ! empty($validated['display_name']) ? trim($validated['display_name']) : null,
            'bio' => ! empty($validated['bio']) ? trim($validated['bio']) : null,
            'campus_short_name' => $validated['campus_short_name'],
            'campus_full_name' => $validated['campus_full_name'],
            'angkatan' => $validated['angkatan'],
            'nim_masked' => $nimMasked,
            'role_label' => "Mahasiswa {$validated['campus_short_name']} '{$validated['angkatan']}",
            'status' => 'active',
            'last_seen_at' => now(),
        ]);

        return back()->with('success', 'Pengguna kampus berhasil ditambahkan.');
    }

    public function edit(TalkieUser $user): View
    {
        return view('admin.users.edit', compact('user'));
    }

    public function update(Request $request, TalkieUser $user): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', Rule::unique('talkie_users', 'email')->ignore($user->id)],
            'display_name' => ['nullable', 'string', 'max:150'],
            'handle' => ['nullable', 'string', 'max:100'],
            'bio' => ['nullable', 'string', 'max:255'],
            'campus_short_name' => ['required', 'string', 'max:50'],
            'campus_full_name' => ['required', 'string', 'max:191'],
            'angkatan' => ['required', 'string', 'max:10'],
            'nim_masked' => ['nullable', 'string', 'max:30'],
            'status' => ['required', 'in:active,suspended,banned'],
            'avatar' => ['nullable', 'image', 'max:5120'],
            'remove_avatar' => ['nullable', 'boolean'],
        ]);

        $rawHandle = ltrim(trim((string) ($validated['handle'] ?? '')), '@');
        $cleanHandle = $rawHandle !== '' ? '@' . $rawHandle : null;

        $avatarUrl = $user->avatar_url;

        if ($request->boolean('remove_avatar') && $avatarUrl) {
            if (str_starts_with($avatarUrl, '/uploads/avatars/')) {
                $oldPath = public_path(ltrim($avatarUrl, '/'));
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }
            $avatarUrl = null;
        }

        if ($request->hasFile('avatar')) {
            $dir = public_path('uploads/avatars');
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            if ($avatarUrl && str_starts_with($avatarUrl, '/uploads/avatars/')) {
                $oldPath = public_path(ltrim($avatarUrl, '/'));
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }
            $file = $request->file('avatar');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $filename = 'avatar_' . $user->id . '_' . time() . '.' . $ext;
            $file->move($dir, $filename);
            $avatarUrl = '/uploads/avatars/' . $filename;
        }

        $nimMasked = ! empty($validated['nim_masked'])
            ? trim($validated['nim_masked'])
            : ($user->nim_masked ?: "{$validated['angkatan']}0121***");

        $user->update([
            'email' => strtolower(trim($validated['email'])),
            'display_name' => ! empty($validated['display_name']) ? trim($validated['display_name']) : null,
            'handle' => $cleanHandle,
            'bio' => ! empty($validated['bio']) ? trim($validated['bio']) : null,
            'avatar_url' => $avatarUrl,
            'campus_short_name' => trim($validated['campus_short_name']),
            'campus_full_name' => trim($validated['campus_full_name']),
            'angkatan' => trim($validated['angkatan']),
            'nim_masked' => $nimMasked,
            'role_label' => "Mahasiswa " . trim($validated['campus_short_name']) . " '" . trim($validated['angkatan']),
            'status' => $validated['status'],
        ]);

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Akun {$user->email} berhasil diperbarui.");
    }

    public function updateStatus(Request $request, TalkieUser $user): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:active,suspended,banned'],
        ]);

        $user->update(['status' => $validated['status']]);

        return back()->with('success', "Status {$user->email} diperbarui menjadi {$validated['status']}.");
    }

    public function destroy(TalkieUser $user): RedirectResponse
    {
        if ($user->avatar_url && str_starts_with($user->avatar_url, '/uploads/avatars/')) {
            $oldPath = public_path(ltrim($user->avatar_url, '/'));
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $user->delete();

        return back()->with('success', 'Pengguna berhasil dihapus.');
    }
}
