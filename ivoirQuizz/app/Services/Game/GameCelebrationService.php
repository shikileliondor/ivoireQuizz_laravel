<?php

namespace App\Services\Game;

use App\Models\City;
use App\Models\Region;
use App\Models\User;
use App\Models\UserCityProgress;
use App\Models\UserStreak;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Félicitations de fin de partie, ajoutées aux réponses de POST /api/sessions,
 * POST /api/v1/game-sessions/{id}/finish et POST /api/v1/league/games/{id}/finish :
 *
 * - unlocked_badges : badges débloqués par cette partie, sinon [] ;
 * - streak : série de jours ; extended_today seulement si cette partie est la première du jour ;
 * - city_completed : ville de Campagne que cette partie vient de terminer, sinon null.
 *
 * before() se relève avant d'enregistrer la partie, after() juste après : seul ce que cette partie
 * a changé est annoncé. Le jour est celui de StreakService (fuseau de l'app, UTC, même date qu'Abidjan).
 */
class GameCelebrationService
{
    public function __construct(private BadgeService $badges) {}

    /** @return array{badges: list<string>, streak_day: mixed, city_done: bool} */
    public function before(User $user, ?int $cityId = null): array
    {
        return [
            'badges' => $this->badges->earned($user),
            'streak_day' => UserStreak::query()->where('user_id', $user->id)->value('last_played_date'),
            'city_done' => $cityId !== null && (bool) UserCityProgress::query()
                ->where('user_id', $user->id)->where('city_id', $cityId)->value('is_completed'),
        ];
    }

    /**
     * Ne lève jamais d'exception : la partie est déjà enregistrée, son résultat doit partir.
     *
     * @param  array{badges: list<string>, streak_day: mixed, city_done: bool}  $before
     * @return array{unlocked_badges: list<array>, streak: array{current: int, longest: int, extended_today: bool}, city_completed: ?array}
     */
    public function after(User $user, array $before, ?City $city = null): array
    {
        try {
            $streak = UserStreak::query()->where('user_id', $user->id)->first();
            $day = $streak?->last_played_date;
            $dayBefore = $before['streak_day'] ? Carbon::parse($before['streak_day']) : null;

            return [
                'unlocked_badges' => $this->badges->unlockNew($user, $before['badges']),
                'streak' => [
                    'current' => (int) ($streak?->current_streak ?? 0),
                    'longest' => (int) ($streak?->longest_streak ?? 0),
                    'extended_today' => $day !== null && $day->isToday() && ! $dayBefore?->isSameDay($day),
                ],
                'city_completed' => $city !== null && ! $before['city_done'] && $this->isCompleted($user, $city)
                    ? ['name' => $city->name, 'next_city_name' => $this->nextCity($city)?->name]
                    : null,
            ];
        } catch (Throwable $exception) {
            report($exception);

            return $this->none($user);
        }
    }

    /** Partie qui ne change rien (déjà enregistrée, terminée sans le joueur) : champs présents et vides. */
    public function none(User $user): array
    {
        $streak = UserStreak::query()->where('user_id', $user->id)->first();

        return [
            'unlocked_badges' => [],
            'streak' => [
                'current' => (int) ($streak?->current_streak ?? 0),
                'longest' => (int) ($streak?->longest_streak ?? 0),
                'extended_today' => false,
            ],
            'city_completed' => null,
        ];
    }

    private function isCompleted(User $user, City $city): bool
    {
        return (bool) UserCityProgress::query()->where('user_id', $user->id)->where('city_id', $city->id)->value('is_completed');
    }

    /** Ville suivante sur la carte : la suivante de la région, sinon la première de la région suivante. */
    private function nextCity(City $city): ?City
    {
        $next = City::query()->where('region_id', $city->region_id)->where('is_active', true)
            ->where('order', '>', $city->order)->orderBy('order')->orderBy('id')->first();
        if ($next) {
            return $next;
        }

        $order = Region::query()->whereKey($city->region_id)->value('order');

        return City::query()->where('cities.is_active', true)
            ->join('regions', 'regions.id', '=', 'cities.region_id')
            ->where('regions.is_active', true)
            ->where('regions.order', '>', $order)
            ->orderBy('regions.order')->orderBy('regions.id')->orderBy('cities.order')->orderBy('cities.id')
            ->select('cities.*')
            ->first();
    }
}
