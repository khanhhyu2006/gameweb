<?php

namespace App\Services;

use App\Models\GameContent;
use App\Models\MatchHistory;
use App\Models\Room;
use App\Models\RoomParticipant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GameService
{
    public function start(Room $room, User $user): Room
    {
        return DB::transaction(function () use ($room, $user): Room {
            $lockedRoom = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();

            abort_unless($lockedRoom->status === 'waiting', 422, 'Chỉ có thể bắt đầu ván mới từ phòng chờ.');

            $players = $lockedRoom->participants()->with('user')->whereNull('left_at')->when(
                $lockedRoom->game_type === 'word_chain',
                fn ($query) => $query->where('is_eliminated', false),
            )->orderBy('joined_at')->orderBy('user_id')->get();

            if ($players->count() < 2) {
                throw ValidationException::withMessages(['room' => 'Cần ít nhất hai người chơi để bắt đầu.']);
            }

            abort_unless($lockedRoom->host_id === $user->id, 403);

            $lockedRoom->current_round = $lockedRoom->current_round + 1;
            $lockedRoom->status = 'playing';
            $lockedRoom->round_started_at = now();
            $lockedRoom->last_activity_at = now();
            $lockedRoom->game_state = $this->makeRoundState($lockedRoom, $players->pluck('user_id')->all());

            $lockedRoom->participants()->update(['is_ready' => false]);
            $lockedRoom->save();

            return $lockedRoom->fresh(['host', 'participants.user']);
        });
    }

    public function pause(Room $room, User $user): Room
    {
        return DB::transaction(function () use ($room, $user): Room {
            $lockedRoom = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedRoom->host_id === $user->id, 403);
            abort_unless($lockedRoom->status === 'playing', 422, 'Chỉ có thể tạm dừng khi ván đang diễn ra.');

            $state = $lockedRoom->game_state ?? [];
            $state['paused_at'] = now()->toIso8601String();
            $lockedRoom->update(['status' => 'paused', 'game_state' => $state]);

            return $lockedRoom->fresh(['host', 'participants.user']);
        });
    }

    public function resume(Room $room, User $user): Room
    {
        return DB::transaction(function () use ($room, $user): Room {
            $lockedRoom = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedRoom->host_id === $user->id, 403);
            abort_unless($lockedRoom->status === 'paused', 422, 'Ván này hiện không bị tạm dừng.');

            $state = $lockedRoom->game_state ?? [];
            $pausedAt = isset($state['paused_at']) ? Carbon::parse($state['paused_at']) : now();
            $pausedSeconds = max(0, (int) $pausedAt->diffInSeconds(now()));

            if (! empty($state['deadline'])) {
                $state['deadline'] = Carbon::parse($state['deadline'])->addSeconds($pausedSeconds)->toIso8601String();
            }

            unset($state['paused_at']);
            $lockedRoom->update(['status' => 'playing', 'game_state' => $state]);

            return $lockedRoom->fresh(['host', 'participants.user']);
        });
    }

    public function act(Room $room, User $user, array $input): Room
    {
        return DB::transaction(function () use ($room, $user, $input): Room {
            $lockedRoom = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            $participant = $lockedRoom->participants()->where('user_id', $user->id)->firstOrFail();

            abort_unless($lockedRoom->status === 'playing', 422, 'Ván chơi hiện không nhận thao tác.');

            $state = $lockedRoom->game_state ?? [];
            $this->finishIfExpired($lockedRoom, $state);

            if ($lockedRoom->status !== 'playing') {
                throw ValidationException::withMessages(['game' => 'Lượt chơi vừa kết thúc.']);
            }

            $action = $input['action'] ?? 'answer';

            if ($action === 'chat') {
                $this->appendChat($state, $participant, $input['message'] ?? '');
            } elseif ($lockedRoom->game_type === 'draw_guess' && $action === 'stroke') {
                $this->appendStrokes($state, $participant, $input['strokes'] ?? []);
            } elseif ($lockedRoom->game_type === 'true_false' && ($state['phase'] ?? null) === 'pose' && $action === 'pose') {
                $this->poseTrueFalse($lockedRoom, $participant, $state, $input);
            } else {
                match ($lockedRoom->game_type) {
                    'word_chain' => $this->submitWordChain($lockedRoom, $participant, $state, $input['answer'] ?? ''),
                    'draw_guess' => $this->submitDrawGuess($lockedRoom, $participant, $state, $input['answer'] ?? ''),
                    'true_false' => $this->submitTrueFalse($lockedRoom, $participant, $state, $input['answer'] ?? ''),
                    'word_scramble' => $this->submitScramble($lockedRoom, $participant, $state, $input['answer'] ?? ''),
                    'quick_quiz' => $this->submitQuickQuiz($lockedRoom, $participant, $state, $input['answer'] ?? ''),
                    'emoji_guess' => $this->submitEmojiGuess($lockedRoom, $participant, $state, $input['answer'] ?? ''),
                    default => throw ValidationException::withMessages(['game' => 'Trò chơi không hợp lệ.']),
                };
            }

            $lockedRoom->game_state = $state;
            $lockedRoom->last_activity_at = now();
            $lockedRoom->save();

            return $lockedRoom->fresh(['host', 'participants.user']);
        });
    }

    public function stateFor(Room $room, User $user): array
    {
        $room->refresh();

        if ($room->status === 'playing') {
            DB::transaction(function () use ($room): void {
                $lockedRoom = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
                $state = $lockedRoom->game_state ?? [];
                $this->finishIfExpired($lockedRoom, $state);
            });
            $room->refresh();
        } elseif ($room->status === 'round_summary') {
            $this->advanceRoundIfReady($room);
            $room->refresh();
        }

        $participant = $room->participants()->with('user')->where('user_id', $user->id)->firstOrFail();
        $state = $room->game_state ?? [];
        $showAnswer = in_array($room->status, ['round_summary', 'finished'], true)
            || ($room->game_type === 'draw_guess' && ($state['artist_id'] ?? null) === $user->id);

        if (! $showAnswer) {
            unset($state['answer'], $state['secret']);
        }

        $state['my_feedback'] = $state['feedback'][(string) $user->id] ?? null;
        unset($state['feedback'], $state['used_content']);

        if ($room->status === 'round_summary') {
            $state['next_round_at'] = isset($state['round_finished_at'])
                ? Carbon::parse($state['round_finished_at'])->addSeconds(5)->toIso8601String()
                : now()->addSeconds(5)->toIso8601String();
        }

        if ($room->status === 'playing' && $room->game_type === 'word_chain') {
            $state['my_submitted'] = isset($state['submissions'][(string) $user->id]);
            $state['submissions_count'] = count($state['submissions'] ?? []);
            unset($state['submissions'], $state['used_words']);
        }

        if ($room->status === 'playing' && $room->game_type === 'true_false') {
            $state['my_submitted'] = isset($state['answered'][(string) $user->id]);
            $state['answers_count'] = count($state['answered'] ?? []);
            unset($state['answered']);
        }

        if ($room->status === 'playing' && $room->game_type === 'quick_quiz') {
            $state['my_submitted'] = isset($state['answered'][(string) $user->id]);
            $state['answers_count'] = count($state['answered'] ?? []);
            unset($state['answered']);
        }

        return [
            'room' => [
                'name' => $room->name,
                'code' => $room->room_code,
                'game_type' => $room->game_type,
                'game_name' => config('partyverse.games.'.$room->game_type.'.name'),
                'status' => $room->status,
                'round' => $room->current_round,
                'rounds' => (int) ($state['round_limit'] ?? (in_array($room->game_type, ['word_chain', 'draw_guess', 'true_false'], true)
                    ? max((int) ($room->settings['rounds'] ?? 5), $room->participants()->whereNull('left_at')->count())
                    : (int) ($room->settings['rounds'] ?? 5))),
                'host_id' => $room->host_id,
                'is_host' => $room->host_id === $user->id,
                'can_start' => $room->status === 'waiting' && $room->host_id === $user->id,
                'active_player_id' => $state['active_player_id'] ?? null,
            ],
            'participant' => [
                'id' => $participant->id,
                'user_id' => $user->id,
                'score' => $participant->current_score,
                'eliminated' => $participant->is_eliminated,
            ],
            'players' => $room->participants()->with('user:id,name,username,role')->orderByDesc('current_score')->get()->map(fn (RoomParticipant $entry): array => [
                'id' => $entry->user_id,
                'name' => $entry->user->name,
                'username' => $entry->user->username,
                'score' => $entry->current_score,
                'eliminated' => $entry->is_eliminated,
                'ready' => $entry->is_ready,
            ])->all(),
            'state' => $state,
        ];
    }

    private function advanceRoundIfReady(Room $room): void
    {
        DB::transaction(function () use ($room): void {
            $lockedRoom = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();

            if ($lockedRoom->status !== 'round_summary') {
                return;
            }

            $state = $lockedRoom->game_state ?? [];
            $finishedAt = $state['round_finished_at'] ?? null;

            if ($finishedAt === null || Carbon::parse($finishedAt)->addSeconds(5)->isFuture()) {
                return;
            }

            $players = $lockedRoom->participants()->with('user')->whereNull('left_at')->when(
                $lockedRoom->game_type === 'word_chain',
                fn ($query) => $query->where('is_eliminated', false),
            )->orderBy('joined_at')->orderBy('user_id')->get();

            if ($players->count() < 2) {
                $remainingPlayers = $lockedRoom->participants()->with('user')->whereNull('left_at')->get();

                if ($remainingPlayers->isNotEmpty()) {
                    $this->endMatch($lockedRoom, $state, $remainingPlayers);
                } else {
                    $lockedRoom->update(['status' => 'finished']);
                }

                return;
            }

            $lockedRoom->current_round++;
            $lockedRoom->status = 'playing';
            $lockedRoom->round_started_at = now();
            $lockedRoom->last_activity_at = now();
            $lockedRoom->game_state = $this->makeRoundState($lockedRoom, $players->pluck('user_id')->all());
            $lockedRoom->participants()->whereNull('left_at')->update(['is_ready' => false]);
            $lockedRoom->save();
        });
    }

    private function makeRoundState(Room $room, array $playerIds): array
    {
        $duration = max(10, min(60, (int) ($room->settings['turn_seconds'] ?? 20)));
        $deadline = now()->addSeconds($duration)->toIso8601String();
        $playerCount = $room->participants()->whereNull('left_at')->count();
        $turnByTurnGames = ['word_chain', 'draw_guess', 'true_false'];
        $configuredRounds = (int) ($room->settings['rounds'] ?? 5);
        $defaultRoundLimit = in_array($room->game_type, $turnByTurnGames, true)
            ? max($configuredRounds, $playerCount)
            : $configuredRounds;
        $roundLimit = (int) ($room->game_state['round_limit'] ?? $defaultRoundLimit);
        $usedContent = $room->game_state['used_content'] ?? [];
        $customQuestions = $room->settings['custom_questions'] ?? [];

        if ($room->game_type === 'draw_guess') {
            $roundLimit = min($roundLimit, count($this->contentPool('draw_guess')));
        } elseif ($room->game_type === 'quick_quiz' && $customQuestions !== []) {
            $roundLimit = min($roundLimit, count($customQuestions));
        }

        $activePlayerId = $this->nextPlayerId($room, $playerIds);
        $state = [
            'deadline' => $deadline,
            'submissions' => [],
            'messages' => [],
            'feedback' => [],
            'used_content' => $usedContent,
            'round' => $room->current_round,
            'round_limit' => $roundLimit,
            'player_ids' => $playerIds,
            'active_player_id' => $activePlayerId,
            'turn_owner_id' => $activePlayerId,
        ];

        if ($room->game_type === 'word_chain') {
            $chain = config('partyverse.word_chain');
            $startWords = array_values(array_filter($chain, function (string $candidate) use ($chain): bool {
                $nextToken = $this->lastWord($candidate);

                foreach ($chain as $phrase) {
                    if (explode(' ', $this->normalize($phrase))[0] === $nextToken) {
                        return true;
                    }
                }

                return false;
            }));
            $previousActiveId = (string) ($room->game_state['active_player_id'] ?? '');
            $previousSubmission = $room->game_state['submissions'][$previousActiveId] ?? null;
            $state['word_start'] = ! empty($previousSubmission['valid'])
                ? $previousSubmission['word']
                : ($room->game_state['word_start'] ?? $startWords[array_rand($startWords)]);
            $state['used_words'] = $room->game_state['used_words'] ?? [];
            $state['submissions'] = [];
        } elseif ($room->game_type === 'draw_guess') {
            $artistId = $activePlayerId;
            $state['artist_id'] = $artistId;
            $content = $this->randomContent('draw_guess', $usedContent['draw_guess'] ?? []);
            $state['answer'] = $content['word'];
            $state['used_content']['draw_guess'][] = $this->contentFingerprint('draw_guess', $content);
            $state['strokes'] = [];
            $state['guessed'] = [];
        } elseif ($room->game_type === 'true_false') {
            $state['question'] = null;
            $state['phase'] = 'pose';
            $state['answered'] = [];
        } elseif ($room->game_type === 'quick_quiz') {
            $customQuestionPool = $customQuestions === [] ? null : array_map(
                fn (array $question): array => ['question' => $question['question'], 'answer' => $question['answer']],
                $customQuestions,
            );
            $question = $this->randomContent('quick_quiz', $usedContent['quick_quiz'] ?? [], $customQuestionPool);
            $state['question'] = $question['question'];
            if ($customQuestionPool !== null) {
                $state['custom_answer'] = true;
                $state['answer'] = $question['answer'];
            } else {
                $state['options'] = $question['options'];
                $state['answer'] = $question['options'][(int) $question['answer']];
            }
            $state['used_content']['quick_quiz'][] = $this->contentFingerprint('quick_quiz', $question);
            $state['answered'] = [];
        } elseif ($room->game_type === 'emoji_guess') {
            $puzzle = $this->randomContent('emoji_guess', $usedContent['emoji_guess'] ?? []);
            $state['emoji'] = $puzzle['emoji'];
            $state['answer'] = $puzzle['answer'];
            $state['used_content']['emoji_guess'][] = $this->contentFingerprint('emoji_guess', $puzzle);
            $state['solved'] = [];
        } else {
            $content = $this->randomContent('word_scramble', $usedContent['word_scramble'] ?? []);
            $phrase = $content['phrase'];
            $state['answer'] = $phrase;
            $state['used_content']['word_scramble'][] = $this->contentFingerprint('word_scramble', $content);
            $state['scrambled'] = $this->scramble($phrase);
            $state['solved'] = [];
        }

        return $state;
    }

    private function randomContent(string $gameType, array $used = [], ?array $pool = null): array
    {
        $pool ??= $this->contentPool($gameType);
        $available = array_values(array_filter($pool, fn (array $content): bool => ! in_array(
            $this->contentFingerprint($gameType, $content),
            $used,
            true,
        )));

        if ($available === []) {
            throw ValidationException::withMessages(['game' => 'Hết câu hỏi mới cho trò này. Hãy tạo ván mới hoặc bổ sung thêm nội dung.']);
        }

        return $available[array_rand($available)];
    }

    private function contentPool(string $gameType): array
    {
        $communityContent = GameContent::query()
            ->where('game_type', $gameType)
            ->where('is_approved', true)
            ->get()
            ->map(fn (GameContent $content): mixed => $content->content_data)
            ->filter(fn (mixed $content): bool => is_array($content) && $content !== [])
            ->all();

        $staticContent = config('partyverse.'.$gameType, []);
        $staticContent = match ($gameType) {
            'draw_guess' => array_map(fn (string $word): array => ['word' => $word], $staticContent),
            'word_scramble' => array_map(fn (string $phrase): array => ['phrase' => $phrase], $staticContent),
            default => $staticContent,
        };

        $uniqueContent = [];
        $seen = [];

        foreach ([...$communityContent, ...$staticContent] as $content) {
            if (! is_array($content) || $content === []) {
                continue;
            }

            $fingerprint = $this->contentFingerprint($gameType, $content);

            if (! isset($seen[$fingerprint])) {
                $seen[$fingerprint] = true;
                $uniqueContent[] = $content;
            }
        }

        return $uniqueContent;
    }

    private function contentFingerprint(string $gameType, mixed $content): string
    {
        $normalizedContent = $this->normalizeContent($content);

        return hash('sha256', $gameType.'|'.json_encode($normalizedContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function normalizeContent(mixed $content): mixed
    {
        if (is_string($content)) {
            return $this->normalize($content);
        }

        if (! is_array($content)) {
            return $content;
        }

        if (! array_is_list($content)) {
            ksort($content);
        }

        foreach ($content as $key => $value) {
            $content[$key] = $this->normalizeContent($value);
        }

        return $content;
    }

    private function submitWordChain(Room $room, RoomParticipant $participant, array &$state, mixed $answer): void
    {
        $this->assertActivePlayer($participant, $state);
        $word = $this->normalize($answer);
        $dictionary = array_map($this->normalize(...), config('partyverse.word_chain'));
        $startToken = $this->lastWord($state['word_start']);
        $firstToken = explode(' ', $word)[0] ?? '';
        $hasSubmitted = isset($state['submissions'][(string) $participant->user_id]);

        if ($participant->is_eliminated || $hasSubmitted) {
            throw ValidationException::withMessages(['answer' => 'Bạn đã nộp đáp án cho lượt này.']);
        }

        if ($firstToken !== $startToken || ! in_array($word, $dictionary, true) || in_array($word, $state['used_words'], true)) {
            $participant->update(['is_eliminated' => true, 'streak_count' => 0]);
            $state['submissions'][(string) $participant->user_id] = ['valid' => false, 'word' => $word];
            $state['feedback'][(string) $participant->user_id] = ['correct' => false, 'message' => 'Từ chưa hợp lệ. Bạn bị loại khỏi lượt Nối từ.'];
            $this->appendChat($state, $participant, 'bị loại khỏi lượt Nối từ.');
        } else {
            $participant->increment('current_score', 50 + min(50, mb_strlen($word) * 2));
            $participant->increment('streak_count');
            $state['used_words'][] = $word;
            $state['submissions'][(string) $participant->user_id] = ['valid' => true, 'word' => $word];
            $state['feedback'][(string) $participant->user_id] = ['correct' => true, 'message' => 'Nối từ chính xác! Từ của bạn đã thành đề cho người kế tiếp.'];
            $this->appendChat($state, $participant, 'đã nối từ chính xác!');
        }

        $this->finishRound($room, $state);
    }

    private function assertActivePlayer(RoomParticipant $participant, array $state): void
    {
        if (isset($state['active_player_id'])) {
            abort_unless((int) $state['active_player_id'] === $participant->user_id, 403, 'Đây chưa phải lượt của bạn.');
        }
    }

    private function poseTrueFalse(Room $room, RoomParticipant $participant, array &$state, array $input): void
    {
        $this->assertActivePlayer($participant, $state);

        $statement = trim(strip_tags((string) ($input['statement'] ?? '')));
        $answer = filter_var($input['answer'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if (mb_strlen($statement) < 5 || mb_strlen($statement) > 180) {
            throw ValidationException::withMessages(['statement' => 'Mệnh đề cần dài từ 5 đến 180 ký tự.']);
        }

        if ($answer === null) {
            throw ValidationException::withMessages(['answer' => 'Hãy chọn mệnh đề này là Thật hay Giả.']);
        }

        $statementKey = $this->contentFingerprint('true_false', $this->normalize($statement));
        $usedStatements = $state['used_content']['true_false'] ?? [];

        if (in_array($statementKey, $usedStatements, true)) {
            throw ValidationException::withMessages(['statement' => 'Mệnh đề này đã xuất hiện trong ván rồi. Hãy ra đề khác.']);
        }

        $usedStatements[] = $statementKey;
        $state['used_content']['true_false'] = $usedStatements;

        $state['question'] = $statement;
        $state['answer'] = $answer;
        $state['phase'] = 'answer';
        $state['question_author_id'] = $participant->user_id;
        $state['active_player_id'] = $this->nextPlayerAfter($state['player_ids'], $participant->user_id);
        $state['deadline'] = now()->addSeconds(max(10, min(60, (int) ($room->settings['turn_seconds'] ?? 20))))->toIso8601String();
        $state['answered'] = [];
    }

    private function nextPlayerAfter(array $playerIds, int $userId): int
    {
        $currentIndex = array_search($userId, $playerIds, true);

        return (int) $playerIds[$currentIndex === false ? 0 : ($currentIndex + 1) % count($playerIds)];
    }

    private function nextPlayerId(Room $room, array $playerIds): int
    {
        $previousState = $room->game_state ?? [];
        $previousOrder = $previousState['player_ids'] ?? $playerIds;
        $previousPlayerId = $previousState['turn_owner_id'] ?? $previousState['active_player_id'] ?? null;

        if ($previousPlayerId === null || $previousOrder === []) {
            return (int) $playerIds[0];
        }

        $previousIndex = array_search($previousPlayerId, $previousOrder, true);

        if ($previousIndex === false) {
            $previousOrder = $playerIds;
            $previousIndex = array_search($previousPlayerId, $previousOrder, true);
        }

        if ($previousIndex === false) {
            return (int) $playerIds[0];
        }

        for ($offset = 1; $offset <= count($previousOrder); $offset++) {
            $candidate = $previousOrder[($previousIndex + $offset) % count($previousOrder)];

            if (in_array($candidate, $playerIds, true)) {
                return (int) $candidate;
            }
        }

        return (int) $playerIds[0];
    }

    private function submitTrueFalse(Room $room, RoomParticipant $participant, array &$state, mixed $answer): void
    {
        abort_unless(($state['phase'] ?? null) === 'answer', 422, 'Người chơi trước chưa ra mệnh đề.');
        $answers = $state['answered'] ?? [];
        $key = (string) $participant->user_id;

        abort_unless($participant->user_id !== ($state['question_author_id'] ?? null), 403, 'Người ra mệnh đề không trả lời câu của mình.');

        if (isset($answers[$key])) {
            throw ValidationException::withMessages(['answer' => 'Bạn đã trả lời câu này rồi.']);
        }

        $choice = filter_var($answer, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($choice === null) {
            throw ValidationException::withMessages(['answer' => 'Hãy chọn Thật hoặc Giả.']);
        }

        $correct = $choice === (bool) $state['answer'];

        if (! $correct) {
            $participant->update(['streak_count' => 0]);
            $state['feedback'][$key] = ['correct' => false, 'message' => 'Chưa đúng, bạn vẫn có thể thử lại trước khi hết giờ.'];
            $this->appendChat($state, $participant, 'trả lời chưa đúng ở câu Thật/Giả, vẫn có thể thử lại.');

            return;
        }

        $streak = $correct ? $participant->streak_count + 1 : 0;
        $points = $correct ? 100 + ($streak * 25) : 0;
        $participant->update(['streak_count' => $streak, 'current_score' => $participant->current_score + $points]);

        if ($correct && isset($state['question_author_id'])) {
            $room->participants()->where('user_id', $state['question_author_id'])->increment('current_score', 50);
        }

        $answers[$key] = ['correct' => true, 'choice' => $choice];
        $state['answered'] = $answers;
        $state['feedback'][$key] = ['correct' => true, 'message' => 'Đúng rồi! Bạn đã ghi điểm.'];
        $this->appendChat($state, $participant, 'trả lời chính xác câu Thật/Giả!');

    }

    private function submitQuickQuiz(Room $room, RoomParticipant $participant, array &$state, mixed $answer): void
    {
        $answers = $state['answered'] ?? [];
        $key = (string) $participant->user_id;

        if (isset($answers[$key])) {
            throw ValidationException::withMessages(['answer' => 'Bạn đã trả lời câu này rồi.']);
        }

        if ($state['custom_answer'] ?? false) {
            $correct = $this->normalize($answer) === $this->normalize($state['answer']);
        } else {
            $choice = filter_var($answer, FILTER_VALIDATE_INT);

            if ($choice === false || ! array_key_exists($choice, $state['options'] ?? [])) {
                throw ValidationException::withMessages(['answer' => 'Hãy chọn một đáp án trong danh sách.']);
            }

            $correct = $state['options'][$choice] === $state['answer'];
        }

        if (! $correct) {
            $participant->update(['streak_count' => 0]);
            $state['feedback'][$key] = ['correct' => false, 'message' => 'Chưa đúng, bạn vẫn có thể chọn lại trước khi hết giờ.'];
            $this->appendChat($state, $participant, 'chọn chưa đúng ở câu đố, vẫn có thể thử lại.');

            return;
        }

        $remaining = max(0, now()->diffInSeconds(Carbon::parse($state['deadline']), false));
        $streak = $participant->streak_count + 1;
        $points = 100 + min(100, $remaining * 5) + ($streak * 15);

        $participant->update(['streak_count' => $streak, 'current_score' => $participant->current_score + $points]);
        $answers[$key] = ['correct' => true, 'points' => $points];
        $state['answered'] = $answers;
        $state['feedback'][$key] = ['correct' => true, 'message' => 'Đúng rồi! Bạn đã ghi điểm.'];
        $this->appendChat($state, $participant, 'trả lời đúng câu đố tốc độ!');

    }

    private function submitEmojiGuess(Room $room, RoomParticipant $participant, array &$state, mixed $answer): void
    {
        $key = (string) $participant->user_id;
        $solved = $state['solved'] ?? [];

        if (isset($solved[$key])) {
            throw ValidationException::withMessages(['answer' => 'Bạn đã giải được câu đố này rồi.']);
        }

        if ($this->normalize($answer) !== $this->normalize($state['answer'])) {
            $participant->update(['streak_count' => 0]);
            $state['feedback'][$key] = ['correct' => false, 'message' => 'Chưa đúng, bạn vẫn có thể đoán lại trước khi hết giờ.'];
            $this->appendChat($state, $participant, 'đoán chưa đúng câu Emoji, vẫn có thể thử lại.');

            return;
        }

        $remaining = max(0, now()->diffInSeconds(Carbon::parse($state['deadline']), false));
        $points = 100 + min(100, $remaining * 3);
        $participant->update([
            'streak_count' => $participant->streak_count + 1,
            'current_score' => $participant->current_score + $points,
        ]);
        $solved[$key] = true;
        $state['solved'] = $solved;
        $state['feedback'][$key] = ['correct' => true, 'message' => 'Chính xác! Bạn đã giải được câu đố.'];
        $this->appendChat($state, $participant, 'đã giải được câu đố Emoji!');

    }

    private function submitScramble(Room $room, RoomParticipant $participant, array &$state, mixed $answer): void
    {
        $answers = $state['solved'] ?? [];
        $key = (string) $participant->user_id;

        if (isset($answers[$key])) {
            throw ValidationException::withMessages(['answer' => 'Bạn đã giải câu này rồi.']);
        }

        $correct = $this->normalize($answer) === $this->normalize($state['answer']);

        if ($correct) {
            $streak = $participant->streak_count + 1;
            $participant->update(['streak_count' => $streak, 'current_score' => $participant->current_score + 100 + ($streak * 20)]);
            $answers[$key] = true;
            $state['solved'] = $answers;
            $state['feedback'][$key] = ['correct' => true, 'message' => 'Đúng rồi! Bạn đã giải được cụm từ.'];
            $this->appendChat($state, $participant, 'đã giải được câu đố!');
        } else {
            $participant->update(['streak_count' => 0]);
            $state['feedback'][$key] = ['correct' => false, 'message' => 'Chưa đúng, bạn vẫn có thể thử lại trước khi hết giờ.'];
            $this->appendChat($state, $participant, 'xếp chữ chưa đúng, vẫn có thể thử lại.');

            return;
        }

    }

    private function submitDrawGuess(Room $room, RoomParticipant $participant, array &$state, mixed $answer): void
    {
        $key = (string) $participant->user_id;

        if ($participant->user_id === ($state['artist_id'] ?? null) || in_array($participant->user_id, $state['guessed'] ?? [], true)) {
            throw ValidationException::withMessages(['answer' => 'Bạn không thể gửi dự đoán lúc này.']);
        }

        $guess = $this->normalize($answer);
        $correct = $guess === $this->normalize($state['answer']);

        if ($correct) {
            $remaining = max(0, now()->diffInSeconds(Carbon::parse($state['deadline']), false));
            $points = 100 + min(100, $remaining * 2);
            $participant->increment('current_score', $points);
            $state['guessed'][] = $participant->user_id;
            $state['submissions'][$key] = ['correct' => true];
            $state['feedback'][$key] = ['correct' => true, 'message' => 'Đoán đúng rồi!'];
            $this->appendChat($state, $participant, 'đoán đúng bức vẽ!');
        } else {
            $state['feedback'][$key] = ['correct' => false, 'message' => 'Chưa đúng, hãy thử đoán tiếp nhé.'];
            $this->appendChat($state, $participant, 'đoán chưa đúng bức vẽ, vẫn có thể thử lại.');
        }

    }

    private function appendStrokes(array &$state, RoomParticipant $participant, mixed $strokes): void
    {
        abort_unless($participant->user_id === ($state['artist_id'] ?? null), 403, 'Chỉ họa sĩ mới được vẽ.');

        if (! is_array($strokes) || count($strokes) > 120) {
            throw ValidationException::withMessages(['strokes' => 'Mỗi lần gửi tối đa 120 điểm vẽ.']);
        }

        foreach ($strokes as $stroke) {
            if (! is_array($stroke) || count($stroke['points'] ?? []) > 120) {
                throw ValidationException::withMessages(['strokes' => 'Nét vẽ không hợp lệ.']);
            }

            $color = $stroke['color'] ?? '#ffffff';

            if (! preg_match('/^#[0-9a-fA-F]{6}$/', (string) $color)) {
                throw ValidationException::withMessages(['strokes' => 'Màu vẽ không hợp lệ.']);
            }

            $points = [];

            foreach ($stroke['points'] as $point) {
                $x = filter_var($point['x'] ?? null, FILTER_VALIDATE_FLOAT);
                $y = filter_var($point['y'] ?? null, FILTER_VALIDATE_FLOAT);

                if ($x === false || $y === false || $x < 0 || $x > 1 || $y < 0 || $y > 1) {
                    throw ValidationException::withMessages(['strokes' => 'Tọa độ nét vẽ không hợp lệ.']);
                }

                $points[] = ['x' => $x, 'y' => $y];
            }

            $state['strokes'][] = [
                'color' => $color,
                'width' => max(1, min(24, (int) ($stroke['width'] ?? 4))),
                'points' => $points,
            ];
        }

        $state['strokes'] = array_slice($state['strokes'], -1500);
    }

    private function appendChat(array &$state, RoomParticipant $participant, mixed $message): void
    {
        $text = trim(strip_tags((string) $message));

        if ($text === '' || mb_strlen($text) > 180) {
            throw ValidationException::withMessages(['message' => 'Tin nhắn cần có từ 1 đến 180 ký tự.']);
        }

        $secret = trim((string) ($state['answer'] ?? ''));

        if (mb_strlen($secret) >= 3 && mb_stripos($text, $secret) !== false) {
            throw ValidationException::withMessages(['message' => 'Tin nhắn không được tiết lộ đáp án.']);
        }

        $state['messages'][] = [
            'user_id' => $participant->user_id,
            'name' => $participant->user()->value('name'),
            'text' => $text,
            'time' => now()->format('H:i'),
        ];
        $state['messages'] = array_slice($state['messages'], -80);
    }

    private function finishIfExpired(Room $room, array $state): void
    {
        if ($room->status !== 'playing' || empty($state['deadline']) || Carbon::parse($state['deadline'])->isFuture()) {
            return;
        }

        if ($room->game_type === 'word_chain') {
            $submitted = array_map('intval', array_keys($state['submissions'] ?? []));
            $activePlayerId = $state['active_player_id'] ?? null;

            if ($activePlayerId !== null) {
                if (! in_array($activePlayerId, $submitted, true)) {
                    $room->participants()->where('user_id', $activePlayerId)->update(['is_eliminated' => true]);
                }
            } else {
                $room->participants()->whereIn('user_id', $state['player_ids'] ?? [])->whereNotIn('user_id', $submitted)->update(['is_eliminated' => true]);
            }
        }

        $this->finishRound($room, $state);
    }

    private function finishRound(Room $room, array &$state): void
    {
        $state['revealed'] = true;
        $state['round_finished_at'] = now()->toIso8601String();
        $participants = $room->participants()->with('user')->orderByDesc('current_score')->get();
        $state['results'] = $participants->map(fn (RoomParticipant $participant): array => [
            'user_id' => $participant->user_id,
            'name' => $participant->user->name,
            'score' => $participant->current_score,
            'eliminated' => $participant->is_eliminated,
        ])->all();
        $aliveCount = $participants->where('is_eliminated', false)->count();
        $roundLimit = max(1, (int) ($state['round_limit'] ?? $room->settings['rounds'] ?? 5));
        $isFinal = $room->current_round >= $roundLimit || ($room->game_type === 'word_chain' && $aliveCount <= 1);

        if ($isFinal) {
            $this->endMatch($room, $state, $participants);
        } else {
            $room->status = 'round_summary';
            $room->game_state = $state;
            $room->save();
        }
    }

    private function endMatch(Room $room, array &$state, $participants): void
    {
        $winner = $participants->sortByDesc(fn (RoomParticipant $participant): int => [! $participant->is_eliminated, $participant->current_score])->first();
        $duration = $room->round_started_at?->diffInSeconds(now()) ?? 0;

        MatchHistory::query()->create([
            'room_id' => $room->id,
            'winner_id' => $winner?->user_id,
            'game_type' => $room->game_type,
            'player_count' => $participants->count(),
            'duration_sec' => $duration,
            'ended_at' => now(),
        ]);

        foreach ($participants as $participant) {
            $participant->user->increment('total_score', $participant->current_score);
            $participant->user->increment('xp', (int) floor($participant->current_score / 10));
        }

        $winner?->user?->increment('wins');
        $room->status = 'finished';
        $state['winner_id'] = $winner?->user_id;
        $room->game_state = $state;
        $room->save();
    }

    private function scramble(string $phrase): string
    {
        $letters = preg_split('//u', str_replace(' ', '', mb_strtolower($phrase)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        shuffle($letters);

        return implode(' ', $letters);
    }

    private function normalize(mixed $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''));
    }

    private function lastWord(string $phrase): string
    {
        $words = explode(' ', $this->normalize($phrase));

        return (string) end($words);
    }
}
