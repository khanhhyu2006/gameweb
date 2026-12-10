<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CommunityContentController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\LobbyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RoomController;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome', [
        'games' => config('partyverse.games'),
        'publicRooms' => Room::query()->publicWaiting()->withCount('participants')->latest()->limit(3)->get(),
        'playerCount' => User::query()->where('role', 'player')->count(),
    ]);
})->name('home');

Route::get('/leaderboard', [LeaderboardController::class, 'index'])->name('leaderboard.index');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'loginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1')->name('login.store');
    Route::get('/register', [AuthController::class, 'registerForm'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:4,1')->name('register.store');
});

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware(['auth', 'not_banned'])->group(function (): void {
    Route::get('/lobby', [LobbyController::class, 'index'])->name('lobby.index');
    Route::get('/lobby/games/{game}', [LobbyController::class, 'showGame'])->name('lobby.game');
    Route::post('/rooms', [RoomController::class, 'store'])->name('rooms.store');
    Route::post('/rooms/join', [RoomController::class, 'join'])->name('rooms.join');
    Route::get('/rooms/{room:room_code}', [RoomController::class, 'show'])->name('rooms.show');
    Route::put('/rooms/{room:room_code}', [RoomController::class, 'update'])->name('rooms.update');
    Route::post('/rooms/{room:room_code}/start', [RoomController::class, 'start'])->name('rooms.start');
    Route::post('/rooms/{room:room_code}/pause', [RoomController::class, 'pause'])->name('rooms.pause');
    Route::post('/rooms/{room:room_code}/resume', [RoomController::class, 'resume'])->name('rooms.resume');
    Route::post('/rooms/{room:room_code}/participants/{user}/kick', [RoomController::class, 'kick'])->name('rooms.kick');
    Route::post('/rooms/{room:room_code}/leave', [RoomController::class, 'leave'])->name('rooms.leave');
    Route::post('/rooms/{room:room_code}/host', [RoomController::class, 'transferHost'])->name('rooms.host');
    Route::post('/rooms/{room:room_code}/reports', [RoomController::class, 'report'])->middleware('throttle:6,1')->name('rooms.report');
    Route::get('/rooms/{room:room_code}/state', [GameController::class, 'state'])->name('rooms.state');
    Route::post('/rooms/{room:room_code}/act', [GameController::class, 'act'])->middleware('throttle:game-actions')->name('rooms.act');
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/contributions', [CommunityContentController::class, 'store'])->middleware('throttle:5,10')->name('contributions.store');
    Route::prefix('admin')->name('admin.')->middleware('admin')->group(function (): void {
        Route::get('/', [AdminController::class, 'index'])->name('index');
        Route::post('/content/{content}/approve', [AdminController::class, 'approveContent'])->name('content.approve');
        Route::delete('/content/{content}', [AdminController::class, 'deleteContent'])->name('content.delete');
        Route::post('/reports/{report}', [AdminController::class, 'reviewReport'])->name('reports.review');
    });
});
