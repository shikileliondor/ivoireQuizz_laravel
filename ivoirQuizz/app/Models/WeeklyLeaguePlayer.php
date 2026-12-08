<?php

namespace App\Models;

use App\Enums\LeagueDivision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Place d'un joueur dans un groupe pour une saison, et son résultat une fois la saison close. */
class WeeklyLeaguePlayer extends Model
{
    public const PROMOTED = 'promoted';

    public const STAYED = 'stayed';

    public const RELEGATED = 'relegated';

    protected $guarded = [];

    protected $casts = [
        'division' => LeagueDivision::class,
        'to_division' => LeagueDivision::class,
        'points' => 'integer',
        'final_rank' => 'integer',
        'points_reached_at' => 'datetime',
    ];

    public function season(): BelongsTo
    {
        return $this->belongsTo(WeeklyLeagueSeason::class, 'season_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(WeeklyLeagueGroup::class, 'group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Rang actuel dans le groupe, avec le même départage que WeeklyLeagueGroup::ranking(). */
    public function currentRank(): int
    {
        return 1 + static::query()->where('group_id', $this->group_id)->where(fn ($ahead) => $ahead
            ->where('points', '>', $this->points)
            ->orWhere(fn ($tie) => $tie->where('points', $this->points)->where('points_reached_at', '<', $this->points_reached_at))
            ->orWhere(fn ($tie) => $tie->where('points', $this->points)->where('points_reached_at', $this->points_reached_at)->where('id', '<', $this->id))
        )->count();
    }
}
