<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\View\View;

class LeaderboardController extends Controller
{
    public function index(): View
    {
        return view('leaderboard.index', [
            'players' => User::query()->where('role', 'player')->orderByDesc('total_score')->orderBy('id')->paginate(25),
        ]);
    }
}
