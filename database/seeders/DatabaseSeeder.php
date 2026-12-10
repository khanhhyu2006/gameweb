<?php

namespace Database\Seeders;

use App\Models\GameContent;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $accounts = [
            ['name' => 'PartyVerse Admin', 'username' => 'admin', 'email' => 'admin@partyverse.test', 'password' => 'Admin@123', 'role' => 'admin', 'xp' => 2500],
            ['name' => 'Minh Anh', 'username' => 'minhanh', 'email' => 'minhanh@partyverse.test', 'password' => 'Player@123', 'role' => 'player', 'xp' => 2200, 'total_score' => 8600, 'wins' => 14],
            ['name' => 'Hoàng Long', 'username' => 'hoanglong', 'email' => 'hoanglong@partyverse.test', 'password' => 'Player@123', 'role' => 'player', 'xp' => 1700, 'total_score' => 7100, 'wins' => 11],
            ['name' => 'Thảo Chi', 'username' => 'thaochi', 'email' => 'thaochi@partyverse.test', 'password' => 'Player@123', 'role' => 'player', 'xp' => 1300, 'total_score' => 5900, 'wins' => 8],
        ];

        foreach ($accounts as $account) {
            User::query()->updateOrCreate(['username' => $account['username']], $account);
        }

        if (! GameContent::query()->exists()) {
            foreach (config('partyverse.true_false') as $question) {
                GameContent::query()->create([
                    'game_type' => 'true_false', 'category' => 'Kiến thức vui',
                    'content_data' => $question, 'is_approved' => true,
                ]);
            }

            foreach (config('partyverse.draw_guess') as $word) {
                GameContent::query()->create([
                    'game_type' => 'draw_guess', 'category' => 'Đồ vật và thiên nhiên',
                    'content_data' => ['word' => $word], 'is_approved' => true,
                ]);
            }

            foreach (config('partyverse.word_scramble') as $phrase) {
                GameContent::query()->create([
                    'game_type' => 'word_scramble', 'category' => 'Tiếng Việt',
                    'content_data' => ['phrase' => $phrase], 'is_approved' => true,
                ]);
            }
        }
    }
}
