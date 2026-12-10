<?php

namespace App\Http\Controllers;

use App\Models\GameContent;
use App\Models\User;
use App\Models\UserReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function index(): View
    {
        return view('admin.index', [
            'contents' => GameContent::query()->where('is_approved', false)->with('creator:id,name,username')->latest()->paginate(15, ['*'], 'contents'),
            'reports' => UserReport::query()->where('status', 'pending')->with(['reporter:id,name,username', 'reportedUser:id,name,username', 'room:id,name,room_code'])->latest()->paginate(15, ['*'], 'reports'),
            'stats' => [
                'players' => User::query()->where('role', 'player')->count(),
                'rooms' => DB::table('rooms')->whereIn('status', ['waiting', 'playing'])->count(),
                'pending' => GameContent::query()->where('is_approved', false)->count() + UserReport::query()->where('status', 'pending')->count(),
            ],
        ]);
    }

    public function approveContent(GameContent $content): RedirectResponse
    {
        $content->update(['is_approved' => true]);

        return back()->with('status', 'Nội dung đã được duyệt.');
    }

    public function deleteContent(GameContent $content): RedirectResponse
    {
        $content->delete();

        return back()->with('status', 'Nội dung đã được gỡ.');
    }

    public function reviewReport(Request $request, UserReport $report): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:dismiss,resolve'], 'ban' => ['nullable', 'in:none,24h,permanent'],
        ]);
        DB::transaction(function () use ($request, $report, $data): void {
            $report->update([
                'status' => $data['decision'] === 'resolve' ? 'resolved' : 'dismissed',
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
            ]);
            $target = $report->reportedUser;
            if ($data['decision'] === 'resolve' && ($data['ban'] ?? 'none') === '24h') {
                $target->update(['banned_until' => now()->addDay()]);
            } elseif ($data['decision'] === 'resolve' && ($data['ban'] ?? 'none') === 'permanent') {
                $target->update(['is_permanently_banned' => true, 'banned_until' => null]);
            }
        });

        return back()->with('status', 'Báo cáo đã được xử lý.');
    }
}
