<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Services\GameService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GameController extends Controller
{
    public function state(Request $request, Room $room, GameService $games): JsonResponse
    {
        abort_unless($room->participants()->where('user_id', $request->user()->id)->exists(), 403);

        return response()->json($games->stateFor($room, $request->user()));
    }

    public function act(Request $request, Room $room, GameService $games): JsonResponse
    {
        abort_unless($room->participants()->where('user_id', $request->user()->id)->exists(), 403);
        $data = $request->validate([
            'action' => ['nullable', 'in:answer,pose,stroke,chat,clue,vote'], 'answer' => ['nullable', 'string', 'max:100'],
            'statement' => ['nullable', 'string', 'max:180'], 'message' => ['nullable', 'string', 'max:180'],
            'clue' => ['nullable', 'string', 'max:120'], 'target_id' => ['nullable', 'integer'],
            'strokes' => ['nullable', 'array', 'max:120'],
        ]);
        $games->act($room, $request->user(), $data);

        return response()->json($games->stateFor($room, $request->user()));
    }
}
