<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Saison du mode Ligue : une semaine, du lundi 00:00 au dimanche 23:59:59 (Africa/Abidjan). */
class WeeklyLeagueSeason extends Model
{
    public const ACTIVE = 'active';

    public const CLOSED = 'closed';

    protected $guarded = [];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function groups(): HasMany
    {
        return $this->hasMany(WeeklyLeagueGroup::class, 'season_id');
    }

    public function players(): HasMany
    {
        return $this->hasMany(WeeklyLeaguePlayer::class, 'season_id');
    }

    public function games(): HasMany
    {
        return $this->hasMany(WeeklyLeagueGame::class, 'season_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
