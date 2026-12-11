<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GameQuestionHistory extends Model
{
    protected $fillable = ['user_id', 'game_type', 'fingerprint', 'last_used_at'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }
}
