<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Models\RoomParticipant;
use App\Models\UserReport;
use App\Services\GameService;
use App\Services\RoomQuestionImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RoomController extends Controller
{
    public function store(Request $request, RoomQuestionImporter $questionImporter): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:80'],
            'game_type' => ['required', 'string', 'in:'.implode(',', array_keys(config('partyverse.games')))],
            'is_private' => ['nullable', 'boolean'], 'turn_seconds' => ['required', 'integer', 'between:10,60'],
            'rounds' => ['required', 'integer', 'between:1,20'],
            'questions_text' => ['nullable', 'string', 'max:20000'],
            'questions_file' => ['nullable', 'file', 'mimes:docx', 'extensions:docx', 'max:2048'],
        ]);
        $customQuestions = $this->questionSetFromRequest($request, $questionImporter);

        $room = DB::transaction(function () use ($request, $data, $customQuestions): Room {
            do {
                $code = Str::upper(Str::random(6));
            } while (Room::query()->where('room_code', $code)->exists());

            $room = Room::query()->create([
                'room_code' => $code, 'host_id' => $request->user()->id, 'name' => $data['name'],
                'game_type' => $data['game_type'], 'status' => 'waiting',
                'is_private' => $request->boolean('is_private'),
                'settings' => [
                    'turn_seconds' => (int) $data['turn_seconds'],
                    'rounds' => (int) $data['rounds'],
                    'custom_questions' => $customQuestions,
                    'question_history_owner_id' => $request->user()->id,
                ],
                'last_activity_at' => now(),
            ]);
            $room->participants()->create(['user_id' => $request->user()->id, 'joined_at' => now()]);

            return $room;
        });

        return redirect()->route('rooms.show', $room)->with('status', 'Phòng đã được tạo. Mời bạn bè bằng mã phòng nhé!');
    }

    public function join(Request $request): RedirectResponse
    {
        $data = $request->validate(['room_code' => ['required', 'string', 'size:6']]);
        $room = Room::query()->where('room_code', mb_strtoupper($data['room_code']))->firstOrFail();
        abort_unless($room->status === 'waiting', 422, 'Phòng này đã bắt đầu hoặc đã kết thúc.');
        RoomParticipant::query()->updateOrCreate(
            ['room_id' => $room->id, 'user_id' => $request->user()->id],
            ['joined_at' => now(), 'left_at' => null, 'is_eliminated' => false],
        );
        $room->update(['last_activity_at' => now()]);

        return redirect()->route('rooms.show', $room);
    }

    public function show(Room $room, Request $request): View
    {
        $participant = $room->participants()->where('user_id', $request->user()->id)->first();
        abort_unless($participant !== null, 403);

        return view('rooms.show', [
            'room' => $room->load(['host:id,name,username', 'participants.user:id,name,username']),
            'games' => config('partyverse.games'), 'participant' => $participant,
        ]);
    }

    public function update(Request $request, Room $room, RoomQuestionImporter $questionImporter, GameService $games): RedirectResponse
    {
        abort_unless($room->host_id === $request->user()->id && in_array($room->status, ['waiting', 'round_summary', 'finished'], true), 403);
        $isRematch = $room->status === 'finished';
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:80'],
            'game_type' => ['required', 'string', 'in:'.implode(',', array_keys(config('partyverse.games')))],
            'turn_seconds' => ['required', 'integer', 'between:10,60'], 'rounds' => ['required', 'integer', 'between:1,20'],
            'is_private' => ['nullable', 'boolean'],
            'questions_text' => ['nullable', 'string', 'max:20000'],
            'questions_file' => ['nullable', 'file', 'mimes:docx', 'extensions:docx', 'max:2048'],
        ]);
        $customQuestions = $request->exists('questions_text') || $request->hasFile('questions_file')
            ? $this->questionSetFromRequest($request, $questionImporter)
            : ($room->settings['custom_questions'] ?? []);
        $settings = [
            'turn_seconds' => (int) $data['turn_seconds'],
            'rounds' => (int) $data['rounds'],
            'custom_questions' => $customQuestions,
            'question_history_owner_id' => $room->settings['question_history_owner_id'] ?? $room->host_id,
        ];

        if ($isRematch) {
            $games->preserveLastQuestion($room);
        }

        $room->update([
            'name' => $data['name'], 'game_type' => $data['game_type'],
            'is_private' => $request->boolean('is_private'),
            'settings' => $settings,
            'status' => $isRematch ? 'waiting' : $room->status,
            'current_round' => $isRematch ? 0 : $room->current_round,
            'game_state' => $isRematch ? null : $room->game_state,
        ]);
        $room->participants()->update($isRematch
            ? ['is_eliminated' => false, 'current_score' => 0, 'streak_count' => 0]
            : ['is_eliminated' => false]);

        return back()->with('status', 'Cài đặt phòng đã được lưu.');
    }

    /**
     * @return array<int, array{question: string, answer: string}>
     */
    private function questionSetFromRequest(Request $request, RoomQuestionImporter $questionImporter): array
    {
        $manualText = trim((string) $request->input('questions_text', ''));
        $questions = $manualText === '' ? [] : $questionImporter->fromText($manualText);

        if ($request->hasFile('questions_file')) {
            $questions = $questionImporter->merge($questions, $questionImporter->fromDocx($request->file('questions_file')));
        }

        if (($manualText !== '' || $request->hasFile('questions_file')) && $questions === []) {
            throw ValidationException::withMessages([
                'questions_text' => 'Không tìm thấy cặp câu hỏi và đáp án. Hãy nhập theo mẫu “Câu hỏi | Đáp án” hoặc dùng bảng Word có hai cột.',
            ]);
        }

        return $questions;
    }

    public function start(Request $request, Room $room, GameService $games): RedirectResponse
    {
        $games->start($room, $request->user());

        return back()->with('status', 'Ván chơi bắt đầu!');
    }

    public function pause(Request $request, Room $room, GameService $games): RedirectResponse
    {
        $games->pause($room, $request->user());

        return back()->with('status', 'Ván chơi đã được tạm dừng.');
    }

    public function resume(Request $request, Room $room, GameService $games): RedirectResponse
    {
        $games->resume($room, $request->user());

        return back()->with('status', 'Ván chơi đã tiếp tục.');
    }

    public function kick(Request $request, Room $room, User $user): RedirectResponse
    {
        abort_unless($room->host_id === $request->user()->id, 403);
        abort_unless($room->host_id !== $user->id && in_array($room->status, ['waiting', 'round_summary', 'paused'], true), 422);
        $participant = $room->participants()->where('user_id', $user->id)->firstOrFail();
        $participant->update(['left_at' => now()]);

        return back()->with('status', 'Người chơi đã được đưa ra khỏi phòng.');
    }

    public function transferHost(Request $request, Room $room): RedirectResponse
    {
        abort_unless($room->host_id === $request->user()->id, 403);
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        abort_unless($room->participants()->where('user_id', $data['user_id'])->exists(), 422);
        $room->update(['host_id' => (int) $data['user_id']]);

        return back()->with('status', 'Quyền chủ phòng đã được chuyển.');
    }

    public function leave(Request $request, Room $room): RedirectResponse
    {
        $participant = $room->participants()->where('user_id', $request->user()->id)->firstOrFail();
        $participant->update(['left_at' => now()]);

        if ($room->host_id === $request->user()->id) {
            $nextHost = $room->participants()->orderBy('joined_at')->first();
            $room->update($nextHost ? ['host_id' => $nextHost->user_id] : ['status' => 'finished']);
        }

        return redirect()->route('lobby.index')->with('status', 'Bạn đã rời phòng.');
    }

    public function report(Request $request, Room $room): RedirectResponse
    {
        $data = $request->validate([
            'reported_user_id' => ['required', 'integer', 'exists:users,id', 'different:'.(string) $request->user()->id],
            'reason' => ['required', 'in:spam,harassment,cheating,inappropriate'], 'details' => ['nullable', 'string', 'max:500'],
        ]);
        abort_unless($room->participants()->where('user_id', $request->user()->id)->exists(), 403);
        abort_unless($room->participants()->where('user_id', $data['reported_user_id'])->exists(), 422);
        UserReport::query()->create([
            'reporter_id' => $request->user()->id,
            'reported_user_id' => $data['reported_user_id'], 'room_id' => $room->id,
            'reason' => $data['reason'], 'details' => $data['details'] ?? null,
        ]);

        return back()->with('status', 'Báo cáo đã được gửi tới quản trị viên.');
    }
}
