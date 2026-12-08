<?php

namespace App\Models;

use App\Enums\LeagueDivision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WeeklyLeagueGroup extends Model
{
    protected $guarded = [];

    protected $casts = [
        'division' => LeagueDivision::class,
        'size' => 'integer',
    ];

    public function season(): BelongsTo
    {
        return $this->belongsTo(WeeklyLeagueSeason::class, 'season_id');
    }

    public function players(): HasMany
    {
        return $this->hasMany(WeeklyLeaguePlayer::class, 'group_id');
    }

    /** Joueurs dans l'ordre du classement : points, puis premier arrivé à ce total, puis ordre d'entrée. */
    public function ranking(): HasMany
    {
        return $this->players()->orderByDesc('points')->orderBy('points_reached_at')->orderBy('id');
    }
}
