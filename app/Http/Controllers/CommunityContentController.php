<?php

namespace App\Http\Controllers;

use App\Models\GameContent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CommunityContentController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->level >= 2, 403, 'Từ cấp 2, bạn có thể đóng góp nội dung cho cộng đồng.');
        $data = $request->validate([
            'game_type' => ['required', 'in:draw_guess,true_false,word_scramble'],
            'category' => ['required', 'string', 'max:80'], 'content' => ['required', 'string', 'min:3', 'max:180'],
            'answer' => ['required_if:game_type,true_false', 'nullable', 'boolean'],
        ]);
        $contentData = match ($data['game_type']) {
            'draw_guess' => ['word' => trim($data['content'])],
            'word_scramble' => ['phrase' => trim($data['content'])],
            'true_false' => ['statement' => trim($data['content']), 'answer' => (bool) $data['answer']],
        };
        GameContent::query()->create([
            'game_type' => $data['game_type'], 'category' => trim($data['category']),
            'content_data' => $contentData, 'created_by' => $request->user()->id, 'is_approved' => false,
        ]);

        return back()->with('status', 'Gợi ý đã được gửi. Nội dung sẽ xuất hiện sau khi quản trị viên duyệt.');
    }
}
