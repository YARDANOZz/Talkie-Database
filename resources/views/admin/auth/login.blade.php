<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk Admin — Talkie Database</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-gradient-to-br from-slate-950 via-slate-900 to-blue-950 flex items-center justify-center p-4">
<div class="w-full max-w-md bg-white rounded-2xl shadow-2xl p-8 border border-slate-100">
    <div class="flex items-center gap-3 mb-6">
        <div class="w-12 h-12 rounded-2xl bg-gradient-to-br from-sky-400 to-blue-700 flex items-center justify-center text-white font-bold text-xl shadow-lg">
            T
        </div>
        <div>
            <h1 class="text-xl font-bold text-slate-900">Talkie Admin Dashboard</h1>
            <p class="text-xs text-slate-500">Panel Kontrol Database &amp; API Flutter</p>
        </div>
    </div>

    @if ($errors->any())
        <div class="mb-4 p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm">
            {{ $errors->first() }}
        </div>
    @endif

    <form action="{{ route('login.post') }}" method="POST" class="space-y-4">
        @csrf
        <div>
            <label class="block text-sm font-medium text-slate-700 mb-1">Email Admin</label>
            <input type="email" name="email" value="{{ old('email', 'admin@talkie.ac.id') }}" required
                   class="w-full px-4 py-2.5 rounded-xl border border-slate-300 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 outline-none text-sm">
        </div>

        <div>
            <label class="block text-sm font-medium text-slate-700 mb-1">Kata Sandi</label>
            <input type="password" name="password" required placeholder="••••••••"
                   class="w-full px-4 py-2.5 rounded-xl border border-slate-300 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 outline-none text-sm">
        </div>

        <label class="flex items-center gap-2 text-xs text-slate-600">
            <input type="checkbox" name="remember" class="rounded border-slate-300 text-sky-500">
            Ingat sesi saya
        </label>

        <button type="submit"
                class="w-full py-2.5 px-4 rounded-xl bg-blue-700 hover:bg-blue-800 text-white font-semibold text-sm shadow-md transition">
            Masuk ke Dashboard
        </button>
    </form>

    <div class="mt-6 pt-4 border-t border-slate-100 text-xs text-slate-500">
        Akun default: <code class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700">admin@talkie.ac.id</code> /
        <code class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700">password</code>
    </div>
</div>
</body>
</html>
