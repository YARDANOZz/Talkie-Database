<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\ChatManagementController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\MenfessManagementController;
use App\Http\Controllers\Admin\UserManagementController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('admin.dashboard'));

Route::get('/login', [AdminAuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AdminAuthController::class, 'login'])->name('login.post');
Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');

Route::middleware('auth')->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
    Route::post('/users', [UserManagementController::class, 'store'])->name('users.store');
    Route::get('/users/{user}/edit', [UserManagementController::class, 'edit'])->name('users.edit');
    Route::put('/users/{user}', [UserManagementController::class, 'update'])->name('users.update');
    Route::patch('/users/{user}/status', [UserManagementController::class, 'updateStatus'])->name('users.status');
    Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])->name('users.destroy');

    Route::get('/menfess', [MenfessManagementController::class, 'index'])->name('menfess.index');
    Route::post('/menfess', [MenfessManagementController::class, 'store'])->name('menfess.store');
    Route::get('/menfess/{menfess}', [MenfessManagementController::class, 'show'])->name('menfess.show');
    Route::patch('/menfess/{menfess}/status', [MenfessManagementController::class, 'updateStatus'])->name('menfess.status');
    Route::patch('/menfess/{menfess}/toggle-comments', [MenfessManagementController::class, 'toggleComments'])->name('menfess.toggle-comments');
    Route::delete('/menfess/{menfess}', [MenfessManagementController::class, 'destroy'])->name('menfess.destroy');
    Route::delete('/comments/{comment}', [MenfessManagementController::class, 'destroyComment'])->name('comments.destroy');

    Route::get('/chats', [ChatManagementController::class, 'index'])->name('chats.index');
    Route::get('/chats/{chat}', [ChatManagementController::class, 'show'])->name('chats.show');
    Route::post('/chats/{chat}/messages', [ChatManagementController::class, 'sendMessage'])->name('chats.send');
    Route::delete('/chats/{chat}', [ChatManagementController::class, 'destroy'])->name('chats.destroy');
    Route::delete('/chat-messages/{message}', [ChatManagementController::class, 'destroyMessage'])->name('chats.message.destroy');
});
