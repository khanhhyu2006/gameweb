<?php

namespace App\Http\Controllers;

use App\Models\MatchHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $matches = MatchHistory::query()
            ->whereHas('room.allParticipants', fn ($query) => $query->where('user_id', $user->id))
            ->with('winner:id,name,username')->latest('ended_at')->limit(20)->get();

        return view('profile.show', compact('user', 'matches'));
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        if ($request->hasFile('avatar')) {
            $data['avatar_path'] = $request->file('avatar')->store('avatars', 'public');
        }
        unset($data['avatar']);
        $request->user()->update($data);

        return back()->with('status', 'Hồ sơ của bạn đã được cập nhật.');
    }
}
