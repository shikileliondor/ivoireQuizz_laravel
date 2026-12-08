<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WeeklyLeagueGame extends Model
{
    public const STARTED = 'started';

    public const FINISHED = 'finished';

    protected $guarded = [];

    protected $casts = [
        'seconds_per_question' => 'integer',
        'points_per_correct' => 'integer',
        'speed_bonus_max' => 'integer',
        'clock_ms' => 'integer',
        'total_questions' => 'integer',
        'correct_answers' => 'integer',
        'league_points' => 'integer',
        'total_points' => 'integer',
        'rank_before' => 'integer',
        'rank_after' => 'integer',
        'group_size' => 'integer',
        'finished_at' => 'datetime',
        // Félicitations renvoyées par /finish (GameCelebrationService), null si la partie a été close sans le joueur.
        'celebration' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function season(): BelongsTo
    {
        return $this->belongsTo(WeeklyLeagueSeason::class, 'season_id');
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(WeeklyLeaguePlayer::class, 'player_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(WeeklyLeagueAnswer::class, 'game_id');
    }

    public function isFinished(): bool
    {
        return $this->status === self::FINISHED;
    }
}
