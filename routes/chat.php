<?php

use App\Http\Controllers\Chat\ChatCallController;
use App\Http\Controllers\Chat\ChatController;
use App\Http\Controllers\Chat\ChatReviewController;
use App\Http\Controllers\Chat\ChatSyncController;
use App\Http\Middleware\EnforceAccountSecurity;
use App\Http\Middleware\EnforceSecurityPolicy;
use App\Http\Middleware\EnsureChatAllowed;
use App\Http\Middleware\EnsureSessionIsValid;
use App\Http\Middleware\ReadOnlySession;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
| Messages and calls between colleagues (docs/architecture/chat-and-calls.md): the workspace's own session checks (routes/web.php),
| with the session read but never written (ReadOnlySession), then ChatAccess. Loaded by bootstrap/app.php outside the "web"
| group: taking a route out of that group with withoutMiddleware('web') would drop ReadOnlySession and the forgery check too.
*/
Route::prefix('chat')->name('chat.')->whereNumber(['conversation', 'message', 'call', 'user', 'department'])
    ->middleware([EncryptCookies::class, ReadOnlySession::class, PreventRequestForgery::class, 'auth', 'auth.session', EnsureSessionIsValid::class,
        ResolveTenant::class, EnforceSecurityPolicy::class, EnforceAccountSecurity::class, EnsureChatAllowed::class])
    ->group(function (): void {
        Route::post('sync', [ChatSyncController::class, 'sync'])->name('sync');
        Route::post('line', [ChatSyncController::class, 'line'])->middleware('throttle:60,1,chat-line')->name('line');
        Route::get('people', [ChatController::class, 'search'])->middleware('throttle:120,1,chat-search')->name('people');
        Route::get('teams', [ChatController::class, 'teams'])->middleware('throttle:60,1,chat-search')->name('teams');
        Route::get('teams/{department}', [ChatController::class, 'team'])->middleware('throttle:60,1,chat-search')->name('team');
        Route::post('online', [ChatController::class, 'online'])->middleware('throttle:60,1,chat-online')->name('online');
        Route::middleware('throttle:60,1,chat-review')->group(function (): void {
            Route::post('review', [ChatReviewController::class, 'begin'])->name('review');
            Route::get('review/{review}/{conversation}', [ChatReviewController::class, 'messages'])->where('review', '[A-Za-z0-9]{32}')->name('review.messages');
        });
        Route::middleware('throttle:180,1,chat-write')->group(function (): void {
            Route::post('direct', [ChatController::class, 'direct'])->name('direct');
            Route::post('groups', [ChatController::class, 'createGroup'])->name('groups');
            Route::patch('conversations/{conversation}', [ChatController::class, 'rename'])->name('rename');
            Route::post('conversations/{conversation}/members', [ChatController::class, 'addMembers'])->name('members.add');
            Route::delete('conversations/{conversation}/members/{user}', [ChatController::class, 'removeMember'])->name('members.remove');
            Route::get('conversations/{conversation}/messages', [ChatController::class, 'messages'])->name('messages');
            Route::post('conversations/{conversation}/messages', [ChatController::class, 'send'])->name('send');
            Route::post('conversations/{conversation}/read', [ChatController::class, 'read'])->name('read');
            Route::delete('messages/{message}', [ChatController::class, 'takeBack'])->name('messages.remove');
        });
        Route::middleware('throttle:600,1,chat-call')->group(function (): void {
            Route::post('conversations/{conversation}/call', [ChatCallController::class, 'start'])->name('call.start');
            Route::post('calls/{call}/join', [ChatCallController::class, 'join'])->name('call.join');
            Route::post('calls/{call}/decline', [ChatCallController::class, 'decline'])->name('call.decline');
            Route::post('calls/{call}/leave', [ChatCallController::class, 'leave'])->name('call.leave');
            Route::post('calls/{call}/invite', [ChatCallController::class, 'invite'])->name('call.invite');
            Route::post('calls/{call}/mute', [ChatCallController::class, 'mute'])->name('call.mute');
            Route::post('calls/{call}/mute-everyone', [ChatCallController::class, 'muteEveryone'])->name('call.mute-everyone');
            Route::post('calls/{call}/signal', [ChatCallController::class, 'signal'])->name('call.signal');
        });
    });
