<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Models\RoomParticipant;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LobbyController extends Controller
{
    public function index(): View
    {
        $games = config('partyverse.games');
        $roomsQuery = Room::query()->publicWaiting()->with('host:id,name,username')
            ->withCount('participants')->latest('last_activity_at');

        $rooms = $roomsQuery->paginate(12);

        return view('lobby.index', [
            'rooms' => $rooms,
            'games' => $games,
            'onlineCount' => RoomParticipant::query()->whereNull('left_at')
                ->whereHas('room', fn ($query) => $query->whereIn('status', ['waiting', 'playing']))->count(),
        ]);
    }

    public function showGame(Request $request, string $game): View
    {
        $games = config('partyverse.games');
        abort_unless(array_key_exists($game, $games), 404);

        $rooms = Room::query()->publicWaiting()->where('game_type', $game)
            ->with('host:id,name,username')->withCount('participants')
            ->latest('last_activity_at')->paginate(12);

        return view('lobby.game', [
            'gameKey' => $game,
            'game' => $games[$game],
            'rooms' => $rooms,
        ]);
    }
}
