<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GameControllerTest extends TestCase
{
    use RefreshDatabase;

    public static function supportedGames(): array
    {
        return [
            'word chain' => ['word_chain'],
            'draw and guess' => ['draw_guess'],
            'true or false' => ['true_false'],
            'word scramble' => ['word_scramble'],
            'quick quiz' => ['quick_quiz'],
            'emoji guess' => ['emoji_guess'],
            'spy game' => ['spy_game'],
        ];
    }

    #[DataProvider('supportedGames')]
    public function test_each_game_starts_for_every_player_without_leaking_the_answer(string $gameType): void
    {
        [$room, $host, $player] = $this->createRoom($gameType, [], $gameType === 'spy_game' ? 3 : 2);

        $this->actingAs($host)
            ->post(route('rooms.start', $room))
            ->assertRedirect();

        $response = $this->actingAs($player)
            ->getJson(route('rooms.state', $room))
            ->assertOk()
            ->assertJsonPath('room.game_type', $gameType)
            ->assertJsonPath('room.status', 'playing');

        $this->assertArrayNotHasKey('answer', $response->json('state'));
        $this->assertSame('playing', $room->fresh()->status);
        $this->assertSame(1, $room->fresh()->current_round);
    }

    public function test_spy_game_requires_three_players_and_keeps_each_secret_private(): void
    {
        [$smallRoom, $smallRoomHost] = $this->createRoom('spy_game');

        $this->actingAs($smallRoomHost)
            ->post(route('rooms.start', $smallRoom))
            ->assertSessionHasErrors('room');
        $this->assertSame('waiting', $smallRoom->fresh()->status);

        [$room, $host, $firstPlayer, $secondPlayer] = $this->createRoom('spy_game', [], 3);
        $this->actingAs($host)->post(route('rooms.start', $room))->assertRedirect();
        $spyId = $room->fresh()->game_state['spy_id'];
        $privateWords = $room->fresh()->game_state['secret_words'];
        $spyCount = 0;

        foreach ([$host, $firstPlayer, $secondPlayer] as $player) {
            $response = $this->actingAs($player)->getJson(route('rooms.state', $room))->assertOk();
            $response->assertJsonMissingPath('state.spy_id')
                ->assertJsonMissingPath('state.spy_word')
                ->assertJsonMissingPath('state.secret_words')
                ->assertJsonPath('state.my_word', $privateWords[(string) $player->id])
                ->assertJsonPath('state.is_spy', $player->id === $spyId);

            if ($player->id === $spyId) {
                $spyCount++;
            }
        }

        $this->assertSame(1, $spyCount);
    }

    public function test_spy_game_caught_spy_awards_points_and_advances_to_a_fresh_round(): void
    {
        [$room, $host, $firstPlayer, $secondPlayer] = $this->createRoom('spy_game', ['rounds' => 3], 3);
        $players = [$host, $firstPlayer, $secondPlayer];

        $this->actingAs($host)->post(route('rooms.start', $room))->assertRedirect();
        $spyId = (int) $room->fresh()->game_state['spy_id'];
        $this->completeSpyClueAndDiscussionPhases($room, $players);

        $civilianIds = array_values(array_map(
            fn (User $player): int => $player->id,
            array_filter($players, fn (User $player): bool => $player->id !== $spyId),
        ));
        $this->actingAs($players[0])->postJson(route('rooms.act', $room), [
            'action' => 'vote',
            'target_id' => $players[0]->id,
        ])->assertUnprocessable();
        $this->actingAs($players[0])->postJson(route('rooms.act', $room), [
            'action' => 'chat',
            'message' => 'Giải thích vì sao bạn đưa gợi ý đó nhé.',
        ])->assertOk();

        foreach ($players as $player) {
            $targetId = $player->id === $spyId ? $civilianIds[0] : $spyId;
            $response = $this->actingAs($player)->postJson(route('rooms.act', $room), [
                'action' => 'vote',
                'target_id' => $targetId,
            ])->assertOk();
        }

        $response->assertJsonPath('room.status', 'round_summary')
            ->assertJsonPath('state.cycle_result.spy_caught', true)
            ->assertJsonPath('state.cycle_result.winning_side', 'players')
            ->assertJsonPath('state.cycle_result.spy_id', $spyId);
        $this->assertSame(0, $room->participants()->where('user_id', $spyId)->value('current_score'));
        $this->assertSame(100, $room->participants()->where('user_id', $civilianIds[0])->value('current_score'));
        $this->assertDatabaseMissing('match_histories', ['room_id' => $room->id, 'game_type' => 'spy_game']);

        $firstRoundPair = $room->fresh()->game_state['spy_pair'];
        $this->travel(6)->seconds();
        $this->actingAs($players[0])->getJson(route('rooms.state', $room))
            ->assertOk()
            ->assertJsonPath('room.status', 'playing')
            ->assertJsonPath('room.round', 2)
            ->assertJsonPath('state.phase', 'clue');
        $this->assertNotSame($firstRoundPair, $room->fresh()->game_state['spy_pair']);

        for ($round = 2; $round <= 3; $round++) {
            $this->completeSpyClueAndDiscussionPhases($room, $players);
            $spyId = (int) $room->fresh()->game_state['spy_id'];

            foreach ($players as $player) {
                $targetId = $player->id === $spyId
                    ? collect($players)->first(fn (User $candidate): bool => $candidate->id !== $spyId)->id
                    : $spyId;
                $response = $this->actingAs($player)->postJson(route('rooms.act', $room), [
                    'action' => 'vote',
                    'target_id' => $targetId,
                ])->assertOk();
            }

            if ($round < 3) {
                $response->assertJsonPath('room.status', 'round_summary');
                $this->travel(6)->seconds();
                $this->actingAs($players[0])->getJson(route('rooms.state', $room))
                    ->assertOk()
                    ->assertJsonPath('room.round', $round + 1);
            } else {
                $response->assertJsonPath('room.status', 'finished')
                    ->assertJsonPath('state.spy_result.rounds_played', 3);
            }
        }

        $this->assertDatabaseHas('match_histories', ['room_id' => $room->id, 'game_type' => 'spy_game']);
    }

    public function test_spy_game_winner_gets_double_points_when_the_group_eliminates_a_civilian(): void
    {
        [$room, $host, $firstPlayer, $secondPlayer] = $this->createRoom('spy_game', ['rounds' => 1], 3);
        $players = [$host, $firstPlayer, $secondPlayer];

        $this->actingAs($host)->post(route('rooms.start', $room))->assertRedirect();
        $spyId = (int) $room->fresh()->game_state['spy_id'];
        $this->completeSpyClueAndDiscussionPhases($room, $players);

        $civilianIds = array_values(array_map(
            fn (User $player): int => $player->id,
            array_filter($players, fn (User $player): bool => $player->id !== $spyId),
        ));

        foreach ($players as $player) {
            $targetId = $player->id === $civilianIds[0] ? $civilianIds[1] : $civilianIds[0];
            $this->actingAs($player)->postJson(route('rooms.act', $room), [
                'action' => 'vote',
                'target_id' => $targetId,
            ])->assertOk();
        }

        $this->assertSame('finished', $room->fresh()->status);
        $this->assertSame(200, $room->participants()->where('user_id', $spyId)->value('current_score'));
        $this->assertSame(0, $room->participants()->where('user_id', $civilianIds[1])->value('current_score'));
        $this->assertSame(1, $room->fresh()->game_state['spy_result']['rounds_played']);
        $this->assertSame($room->participants()->orderByDesc('current_score')->value('user_id'), $room->fresh()->game_state['winner_id']);
    }

    public function test_spy_game_elimination_resets_all_players_for_the_next_round(): void
    {
        [$room, $host, $firstPlayer, $secondPlayer, $thirdPlayer] = $this->createRoom('spy_game', ['rounds' => 3], 4);
        $players = [$host, $firstPlayer, $secondPlayer, $thirdPlayer];

        $this->actingAs($host)->post(route('rooms.start', $room))->assertRedirect();
        $spyId = (int) $room->fresh()->game_state['spy_id'];
        $this->completeSpyClueAndDiscussionPhases($room, $players);

        $civilianIds = array_values(array_map(
            fn (User $player): int => $player->id,
            array_filter($players, fn (User $player): bool => $player->id !== $spyId),
        ));
        $eliminatedId = $civilianIds[0];

        foreach ($players as $player) {
            $targetId = $player->id === $eliminatedId ? $spyId : $eliminatedId;
            $this->actingAs($player)->postJson(route('rooms.act', $room), [
                'action' => 'vote',
                'target_id' => $targetId,
            ])->assertOk();
        }

        $this->assertSame('round_summary', $room->fresh()->status);
        $this->assertTrue($room->participants()->where('user_id', $eliminatedId)->value('is_eliminated'));

        $this->travel(6)->seconds();
        $this->actingAs($players[0])->getJson(route('rooms.state', $room))
            ->assertOk()
            ->assertJsonPath('room.round', 2)
            ->assertJsonPath('state.phase', 'clue')
            ->assertJsonPath('state.alive_count', 4);

        $this->actingAs(User::findOrFail($eliminatedId))->getJson(route('rooms.state', $room))
            ->assertOk()
            ->assertJsonPath('participant.eliminated', false)
            ->assertJsonPath('state.my_word', $room->fresh()->game_state['secret_words'][(string) $eliminatedId]);
    }

    public function test_quick_quiz_allows_wrong_answers_then_awards_points_for_a_correct_answer(): void
    {
        Config::set('partyverse.quick_quiz', [[
            'question' => 'Thủ đô của Việt Nam là thành phố nào?',
            'options' => ['Huế', 'Hà Nội', 'Đà Nẵng', 'Cần Thơ'],
            'answer' => 1,
        ]]);
        [$room, $host, $player] = $this->createRoom('quick_quiz', ['rounds' => 1]);

        $this->actingAs($host)->post(route('rooms.start', $room))->assertRedirect();
        $this->actingAs($player)->postJson(route('rooms.act', $room), ['answer' => '0'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', false)
            ->assertJsonPath('state.my_submitted', false);

        $this->actingAs($player)->postJson(route('rooms.act', $room), ['answer' => '1'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true)
            ->assertJsonPath('state.my_submitted', true);

        $this->assertGreaterThan(0, $room->participants()->where('user_id', $player->id)->value('current_score'));
        $this->assertSame('playing', $room->fresh()->status);

        $this->travel(11)->seconds();
        $this->actingAs($player)->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('room.status', 'finished');
        $this->assertDatabaseHas('match_histories', ['room_id' => $room->id, 'game_type' => 'quick_quiz']);
    }

    public function test_custom_quiz_accepts_accent_free_answers_without_ending_for_the_other_players(): void
    {
        [$room, $host, $firstPlayer, $secondPlayer] = $this->createRoom('quick_quiz', [
            'rounds' => 1,
            'custom_questions' => [['question' => 'Loại đồ uống làm từ hạt rang?', 'answer' => 'cà phê']],
        ], 3);

        $this->actingAs($host)->post(route('rooms.start', $room))->assertRedirect();
        $this->actingAs($firstPlayer)->postJson(route('rooms.act', $room), ['answer' => 'ca phe'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);

        $this->actingAs($secondPlayer)->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('room.status', 'playing');
        $this->actingAs($secondPlayer)->postJson(route('rooms.act', $room), ['answer' => 'sai'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', false);
        $this->actingAs($secondPlayer)->postJson(route('rooms.act', $room), ['answer' => 'ca phe'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);
        $this->assertGreaterThan(0, $room->participants()->where('user_id', $firstPlayer->id)->value('current_score'));
        $this->assertGreaterThan(0, $room->participants()->where('user_id', $secondPlayer->id)->value('current_score'));
    }

    public function test_question_history_prevents_repeating_a_quiz_question_in_the_hosts_next_room(): void
    {
        Config::set('partyverse.quick_quiz', [
            ['question' => 'Câu hỏi mẫu thứ nhất là gì?', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 0],
            ['question' => 'Câu hỏi mẫu thứ hai là gì?', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 1],
        ]);
        [$firstRoom, $host] = $this->createRoom('quick_quiz');

        $this->actingAs($host)->post(route('rooms.start', $firstRoom))->assertRedirect();
        $firstQuestion = $firstRoom->fresh()->game_state['question'];
        [$secondRoom] = $this->createRoom('quick_quiz', [], 2, $host);

        $this->actingAs($host)->post(route('rooms.start', $secondRoom))->assertRedirect();

        $this->assertNotSame($firstQuestion, $secondRoom->fresh()->game_state['question']);
    }

    public function test_true_false_prompt_rotates_players_and_allows_retries_until_the_deadline(): void
    {
        [$room, $host, $firstPlayer, $secondPlayer] = $this->createRoom('true_false', ['rounds' => 3], 3);

        $this->actingAs($host)->post(route('rooms.start', $room))->assertRedirect();
        $this->actingAs($host)->postJson(route('rooms.act', $room), [
            'action' => 'pose',
            'statement' => 'Mặt Trời là một ngôi sao.',
            'answer' => 'true',
        ])->assertOk();

        $this->actingAs($host)->postJson(route('rooms.act', $room), ['answer' => 'true'])->assertForbidden();

        $this->actingAs($firstPlayer)->postJson(route('rooms.act', $room), ['answer' => 'false'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', false)
            ->assertJsonPath('state.my_submitted', false);
        $this->actingAs($firstPlayer)->postJson(route('rooms.act', $room), ['answer' => 'true'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true)
            ->assertJsonPath('state.my_submitted', true);
        $this->actingAs($secondPlayer)->postJson(route('rooms.act', $room), ['answer' => 'true'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);

        $this->travel(11)->seconds();
        $this->actingAs($secondPlayer)->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('room.status', 'round_summary');

        $this->travel(6)->seconds();
        $this->actingAs($secondPlayer)->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('room.round', 2)
            ->assertJsonPath('room.active_player_id', $firstPlayer->id)
            ->assertJsonPath('state.phase', 'pose');

        $this->assertSame(100, $room->participants()->where('user_id', $host->id)->value('current_score'));
        $this->assertSame('playing', $room->fresh()->status);
    }

    public function test_drawing_game_accepts_multiple_guesses_and_rejects_malformed_strokes(): void
    {
        Config::set('partyverse.draw_guess', ['mặt trời', 'mặt trăng']);
        [$room, $artist, $guesser] = $this->createRoom('draw_guess', ['rounds' => 2]);

        $this->actingAs($artist)->post(route('rooms.start', $room))->assertRedirect();
        $drawAnswer = $room->fresh()->game_state['answer'];
        $this->actingAs($artist)->postJson(route('rooms.act', $room), [
            'action' => 'stroke',
            'strokes' => [['color' => '#123456', 'points' => 'not-an-array']],
        ])->assertUnprocessable();

        $this->actingAs($guesser)->postJson(route('rooms.act', $room), [
            'action' => 'chat',
            'message' => Str::ascii($drawAnswer),
        ])->assertUnprocessable();

        $this->actingAs($guesser)->postJson(route('rooms.act', $room), ['answer' => 'sai'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', false);
        $this->actingAs($guesser)->postJson(route('rooms.act', $room), ['answer' => Str::ascii($drawAnswer)])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);

        $this->assertGreaterThan(0, $room->participants()->where('user_id', $guesser->id)->value('current_score'));

        $this->travel(11)->seconds();
        $this->actingAs($guesser)->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('room.status', 'round_summary');
        $this->travel(6)->seconds();
        $this->actingAs($guesser)->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('room.round', 2)
            ->assertJsonPath('room.active_player_id', $guesser->id);
        $this->assertNotSame($drawAnswer, $room->fresh()->game_state['answer']);
        $this->actingAs($artist)->getJson(route('rooms.state', $room))->assertJsonMissingPath('state.answer');
    }

    public function test_emoji_and_scramble_games_accept_accent_free_answers_after_a_wrong_guess(): void
    {
        Config::set('partyverse.emoji_guess', [['emoji' => '☀️🌻', 'answer' => 'hoa hướng dương']]);
        [$emojiRoom, $emojiHost, $emojiPlayer] = $this->createRoom('emoji_guess', ['rounds' => 1]);
        $this->actingAs($emojiHost)->post(route('rooms.start', $emojiRoom))->assertRedirect();

        $this->actingAs($emojiPlayer)->postJson(route('rooms.act', $emojiRoom), ['answer' => 'sai'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', false);
        $this->actingAs($emojiPlayer)->postJson(route('rooms.act', $emojiRoom), ['answer' => 'hoa huong duong'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);
        $this->actingAs($emojiHost)->postJson(route('rooms.act', $emojiRoom), ['answer' => 'hoa huong duong'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);
        $this->assertGreaterThan(0, $emojiRoom->participants()->where('user_id', $emojiPlayer->id)->value('current_score'));

        Config::set('partyverse.word_scramble', ['hoa huong duong']);
        [$scrambleRoom, $scrambleHost, $scramblePlayer] = $this->createRoom('word_scramble', ['rounds' => 1]);
        $this->actingAs($scrambleHost)->post(route('rooms.start', $scrambleRoom))->assertRedirect();

        $this->actingAs($scramblePlayer)->postJson(route('rooms.act', $scrambleRoom), ['answer' => 'sai'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', false);
        $this->actingAs($scramblePlayer)->postJson(route('rooms.act', $scrambleRoom), ['answer' => 'hoa huong duong'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);
        $this->actingAs($scrambleHost)->postJson(route('rooms.act', $scrambleRoom), ['answer' => 'hoa huong duong'])
            ->assertOk()
            ->assertJsonPath('state.my_feedback.correct', true);
        $this->assertGreaterThan(0, $scrambleRoom->participants()->where('user_id', $scramblePlayer->id)->value('current_score'));
    }

    public function test_word_chain_is_turn_based_accepts_unaccented_words_and_advances_automatically(): void
    {
        Config::set('partyverse.word_chain', ['hoa hồng', 'hồng hoa']);
        [$room, $firstPlayer, $secondPlayer] = $this->createRoom('word_chain', ['rounds' => 2]);
        $dictionary = config('partyverse.word_chain');

        $this->actingAs($firstPlayer)->post(route('rooms.start', $room))->assertRedirect();
        $startWord = $room->fresh()->game_state['word_start'];
        $startTokens = explode(' ', $startWord);
        $lastToken = Str::ascii(mb_strtolower((string) end($startTokens)));
        $answer = collect($dictionary)->first(fn (string $word): bool => Str::ascii(mb_strtolower($word)) !== Str::ascii(mb_strtolower($startWord))
            && str_starts_with(Str::ascii(mb_strtolower($word)), $lastToken));

        $this->assertNotNull($answer);
        $asciiAnswer = Str::ascii(mb_strtolower($answer));

        $this->actingAs($secondPlayer)->postJson(route('rooms.act', $room), ['answer' => $asciiAnswer])->assertForbidden();
        $this->actingAs($firstPlayer)->postJson(route('rooms.act', $room), ['answer' => $asciiAnswer])
            ->assertOk()
            ->assertJsonPath('room.status', 'round_summary');

        $this->travel(6)->seconds();
        $this->actingAs($secondPlayer)->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('room.round', 2)
            ->assertJsonPath('room.active_player_id', $secondPlayer->id)
            ->assertJsonPath('state.word_start', $asciiAnswer);

        $nextStartTokens = explode(' ', $asciiAnswer);
        $nextLastToken = (string) end($nextStartTokens);
        $nextAnswer = collect($dictionary)->first(fn (string $word): bool => Str::ascii(mb_strtolower($word)) !== $asciiAnswer
            && str_starts_with(Str::ascii(mb_strtolower($word)), $nextLastToken));

        $this->assertNotNull($nextAnswer);
        $this->actingAs($secondPlayer)->postJson(route('rooms.act', $room), [
            'answer' => Str::ascii(mb_strtolower($nextAnswer)),
        ])->assertOk()
            ->assertJsonPath('room.status', 'finished');

        $this->assertDatabaseHas('match_histories', ['room_id' => $room->id, 'game_type' => 'word_chain']);
        $this->assertGreaterThan(0, $room->participants()->where('user_id', $firstPlayer->id)->value('current_score'));
    }

    /**
     * @return array{0: Room, 1: User, 2: User, 3?: User}
     */
    private function createRoom(string $gameType, array $settings = [], int $playerCount = 2, ?User $host = null): array
    {
        $players = $host === null
            ? User::factory()->count($playerCount)->create()
            : collect([$host])->concat(User::factory()->count($playerCount - 1)->create())->values();
        $host = $players->first();
        $room = Room::query()->create([
            'room_code' => strtoupper(fake()->unique()->lexify('??????')),
            'host_id' => $host->id,
            'name' => 'Test room',
            'game_type' => $gameType,
            'status' => 'waiting',
            'is_private' => true,
            'settings' => array_merge(['turn_seconds' => 10, 'rounds' => 3], $settings),
        ]);

        foreach ($players as $player) {
            $room->participants()->create(['user_id' => $player->id, 'joined_at' => now()]);
        }

        return [$room, ...$players->all()];
    }

    /**
     * @param  array<int, User>  $players
     */
    private function completeSpyClueAndDiscussionPhases(Room $room, array $players): void
    {
        for ($index = 0; $index < count($players); $index++) {
            $activePlayerId = (int) $room->fresh()->game_state['active_player_id'];
            $player = collect($players)->first(fn (User $candidate): bool => $candidate->id === $activePlayerId);
            $this->assertInstanceOf(User::class, $player);

            $this->actingAs($player)->postJson(route('rooms.act', $room), [
                'action' => 'clue',
                'clue' => 'Gợi ý qzxv '.$index,
            ])->assertOk()
                ->assertJsonPath('state.my_feedback.correct', true);

            if ($index < count($players) - 1) {
                $this->travel(6)->seconds();
                $this->actingAs($players[0])->getJson(route('rooms.state', $room))->assertOk()
                    ->assertJsonPath('state.phase', 'clue')
                    ->assertJsonPath('state.clues_count', $index + 1);
            }
        }

        $this->actingAs($players[0])->getJson(route('rooms.state', $room))->assertOk()
            ->assertJsonPath('state.phase', 'vote');
    }
}
