<?php

namespace App\Services\Game;

use App\Models\User;
use App\Models\UserStreak;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class StreakService
{
    public function getOrCreate(User $user): UserStreak
    { return UserStreak::query()->firstOrCreate(['user_id' => $user->id]); }

    /** $playedAt : jour réel d'une partie jouée hors ligne ; une partie plus ancienne que la dernière jouée ne change rien. */
    public function updateAfterGame(User $user, ?CarbonInterface $playedAt = null): UserStreak
    {
        return DB::transaction(function () use ($user, $playedAt): UserStreak {
            $streak = $this->getOrCreate($user);
            $today = $playedAt ? Carbon::instance($playedAt)->setTimezone(config('app.timezone'))->startOfDay() : Carbon::today();
            $yesterday = $today->copy()->subDay();
            if ($streak->last_played_date?->gte($today)) { return $streak; }
            if ($streak->last_played_date?->isSameDay($yesterday)) { $streak->current_streak++; }
            elseif ($streak->last_played_date && $streak->last_played_date->lt($yesterday) && $streak->streak_freezes > 0) { $streak->streak_freezes--; $streak->current_streak = max(1, $streak->current_streak + 1); }
            else { $streak->current_streak = 1; }
            $streak->longest_streak = max($streak->longest_streak, $streak->current_streak); $streak->last_played_date = $today; $streak->save(); return $streak;
        });
    }
}
