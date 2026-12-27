<?php

use App\Http\Controllers\Api\TalkieApiController;
use App\Http\Middleware\VerifyFirebaseIdToken;
use App\Http\Middleware\VerifyOptionalFirebaseIdToken;
use Illuminate\Support\Facades\Route;

Route::get('/health', [TalkieApiController::class, 'health']);
Route::get('/avatars/{filename}', [TalkieApiController::class, 'serveAvatar']);

Route::middleware(VerifyOptionalFirebaseIdToken::class)->group(function () {
    Route::get('/users', [TalkieApiController::class, 'getUsers']);
    Route::get('/users/detail', [TalkieApiController::class, 'getUserDetail']);
    Route::get('/menfess', [TalkieApiController::class, 'getMenfess']);
    Route::get('/menfess/{id}', [TalkieApiController::class, 'showMenfess']);
});

Route::get('/users/profile', [TalkieApiController::class, 'getUserProfile']);

Route::middleware(VerifyFirebaseIdToken::class)->group(function () {
    Route::post('/users/sync', [TalkieApiController::class, 'syncUser']);
    Route::post('/users/fcm-token', [TalkieApiController::class, 'registerFcmToken']);
    Route::delete('/users/fcm-token', [TalkieApiController::class, 'releaseFcmToken']);
    Route::post('/users/profile', [TalkieApiController::class, 'updateUserProfile']);
    Route::post('/users/avatar', [TalkieApiController::class, 'uploadAvatar']);
    Route::post('/users/follow', [TalkieApiController::class, 'toggleFollow']);
    Route::post('/users/greet', [TalkieApiController::class, 'greetUser']);

    Route::post('/menfess/image', [TalkieApiController::class, 'uploadMenfessImage']);
    Route::post('/menfess/video', [TalkieApiController::class, 'uploadMenfessVideo']);
    Route::post('/menfess', [TalkieApiController::class, 'storeMenfess']);
    Route::delete('/menfess/{id}', [TalkieApiController::class, 'destroyMenfess']);
    Route::post('/menfess/{id}/like', [TalkieApiController::class, 'toggleLike']);
    Route::post('/menfess/{id}/repost', [TalkieApiController::class, 'toggleRepost']);
    Route::patch('/menfess/{id}/repost', [TalkieApiController::class, 'updateRepostPrivacy']);
    Route::post('/menfess/{id}/save', [TalkieApiController::class, 'toggleSave']);
    Route::post('/menfess/{id}/comments', [TalkieApiController::class, 'storeComment']);

    Route::match(['put', 'patch'], '/comments/{id}', [TalkieApiController::class, 'updateComment']);
    Route::delete('/comments/{id}', [TalkieApiController::class, 'destroyComment']);
    Route::post('/comments/{id}/like', [TalkieApiController::class, 'toggleCommentLike']);

    Route::get('/notifications', [TalkieApiController::class, 'getNotifications']);
    Route::post('/notifications/read-all', [TalkieApiController::class, 'markAllNotificationsRead']);
    Route::post('/notifications/{id}/read', [TalkieApiController::class, 'markNotificationRead']);

    Route::get('/chats', [TalkieApiController::class, 'getChats']);
    Route::get('/chats/{id}', [TalkieApiController::class, 'showChat']);
    Route::post('/chats', [TalkieApiController::class, 'storeChat']);
    Route::post('/chats/media', [TalkieApiController::class, 'uploadChatMedia']);
    Route::post('/chats/{id}/messages', [TalkieApiController::class, 'storeChatMessage']);
    Route::post('/chats/{id}/messages/{messageId}/poll-vote', [TalkieApiController::class, 'voteChatPoll']);
    Route::post('/chats/{id}/read', [TalkieApiController::class, 'markChatAsRead']);
});
