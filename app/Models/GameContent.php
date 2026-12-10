<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GameContent extends Model
{
    protected $fillable = ['game_type', 'category', 'content_data', 'is_approved', 'created_by'];

    protected function casts(): array
    {
        return ['content_data' => 'array', 'is_approved' => 'boolean'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
