<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    protected $fillable = [
        'room_code', 'host_id', 'name', 'game_type', 'status', 'is_private', 'settings',
        'game_state', 'current_round', 'round_started_at', 'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'game_state' => 'array',
            'is_private' => 'boolean',
            'round_started_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(RoomParticipant::class)->whereNull('left_at');
    }

    public function allParticipants(): HasMany
    {
        return $this->hasMany(RoomParticipant::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(MatchHistory::class);
    }

    public function scopePublicWaiting(Builder $query): Builder
    {
        return $query->where('is_private', false)->where('status', 'waiting');
    }
}
