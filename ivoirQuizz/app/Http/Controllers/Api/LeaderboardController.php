<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Friendship;
use App\Models\User;
use App\Services\Game\PlayerStatsService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeaderboardController extends Controller
{
    private const SCORE = 'COALESCE(points.score, 0)';

    private const CORRECT_ANSWERS = 'COALESCE(points.correct_answers, 0)';

    private const RESPONSE_TIME = 'COALESCE(points.response_time, 0)';

    /** Classement général : les points de toutes les semaines, tous modes confondus (PlayerStatsService). */
    public function global(Request $request, PlayerStatsService $stats): JsonResponse
    {
        [$leaderboard, $current] = $this->board($request->user(), $stats->points());

        return response()->json([
            'success' => true,
            'data' => [
                'leaderboard' => $leaderboard,
                'current_user_rank' => $current['rank'],
                'current_score' => $current['score'],
            ],
            'message' => 'Classement général récupéré.',
        ]);
    }

    /** Points de la semaine du lundi au dimanche, tous modes confondus (PlayerStatsService). */
    public function weekly(Request $request, PlayerStatsService $stats): JsonResponse
    {
        [$weekStart, $nextWeek] = $stats->currentWeek();
        [$leaderboard, $current] = $this->board($request->user(), $stats->points($weekStart, $nextWeek));

        return response()->json([
            'success' => true,
            'data' => [
                'leaderboard' => $leaderboard,
                'current_user_rank' => $current['rank'],
                'weekly_points' => $current['score'],
                'week_start' => $weekStart->toDateString(),
                'week_end' => $nextWeek->subDay()->toDateString(),
            ],
            'message' => 'Classement hebdomadaire récupéré.',
        ]);
    }

    /** Le joueur et ses amis, avec les points du classement général. */
    public function friends(Request $request, PlayerStatsService $stats): JsonResponse
    {
        $userId = $request->user()->id;

        $friendships = Friendship::query()
            ->accepted()
            ->where(function ($query) use ($userId): void {
                $query->where('requester_id', $userId)
                    ->orWhere('receiver_id', $userId);
            })
            ->get(['requester_id', 'receiver_id']);

        $friendIds = $friendships
            ->flatMap(fn (Friendship $friendship) => [$friendship->requester_id, $friendship->receiver_id])
            ->push($userId)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $users = $this->withoutGuests($this->scored($stats->points(userIds: $friendIds)))
            ->whereIn('users.id', $friendIds)
            ->orderByDesc('score')
            ->orderByDesc('correct_answers')
            ->orderBy('response_time')
            ->orderBy('users.id')
            ->get();
        $scorers = $users->filter(fn (User $user): bool => (int) $user->score > 0)->count();

        $rankedUsers = $users->values()->map(function (User $user, int $index) use ($scorers): array {
            return [
                // Sans point, tous à égalité derrière ceux qui en ont.
                'rank' => (int) $user->score > 0 ? $index + 1 : $scorers + 1,
                'id' => $user->id,
                'name' => $user->name,
                'pseudo' => $user->pseudo,
                'avatar_id' => $user->avatar_id,
                'total_score' => (int) $user->score,
                'games_played' => $user->games_played,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => ['leaderboard' => $rankedUsers],
            'message' => 'Classement des amis récupéré.',
        ]);
    }

    /** Return a campaign leaderboard using each player's best score per completed level. */
    public function city(Request $request, City $city): JsonResponse
    {
        $campaignScores = DB::table('user_level_progress as progress')
            ->join('levels', 'levels.id', '=', 'progress.level_id')
            ->where('levels.city_id', $city->id)
            ->where('progress.is_completed', true)
            ->select('progress.user_id')
            ->selectRaw('SUM(progress.best_score) as campaign_score')
            ->groupBy('progress.user_id');

        $leaderboard = $this->withoutGuests(User::query())
            ->joinSub(clone $campaignScores, 'campaign_scores', 'campaign_scores.user_id', '=', 'users.id')
            ->select(['users.id', 'users.name', 'users.pseudo', 'users.avatar_id', 'users.games_played', 'campaign_scores.campaign_score'])
            ->orderByDesc('campaign_scores.campaign_score')
            ->orderBy('users.id')
            ->paginate(100);

        // value() garderait le select existant et renverrait sa première colonne (user_id), pas le score.
        $currentScore = (int) ((clone $campaignScores)
            ->where('progress.user_id', $request->user()->id)
            ->first()?->campaign_score ?? 0);

        $currentUserRank = $request->user()->is_guest ? null : DB::query()
            ->fromSub(clone $campaignScores, 'campaign_scores')
            ->join('users', 'users.id', '=', 'campaign_scores.user_id')
            ->where('users.is_guest', false)
            ->whereNull('users.deleted_at')
            ->where('campaign_score', '>', $currentScore)
            ->count() + 1;

        return response()->json([
            'success' => true,
            'data' => [
                'city' => ['id' => $city->id, 'name' => $city->name],
                'leaderboard' => $leaderboard,
                'campaign_score' => (int) $currentScore,
                'current_user_rank' => $currentUserRank,
            ],
            'message' => 'Classement de la campagne récupéré.',
        ]);
    }

    /**
     * Classement de $points : seuls les joueurs qui ont marqué y figurent. Le rang du joueur suit le même
     * ordre ; sans point, il est à égalité derrière tous ceux qui en ont.
     *
     * @return array{0: LengthAwarePaginator, 1: array{rank: int|null, score: int}}
     */
    private function board(User $user, QueryBuilder $points): array
    {
        $rows = $this->scored($points);
        $leaderboard = $this->withRanks($this->withoutGuests(clone $rows)
            ->whereNotNull('points.user_id')
            ->orderByDesc('score')
            ->orderByDesc('correct_answers')
            ->orderBy('response_time')
            ->orderBy('users.id')
            ->paginate(100));

        return [$leaderboard, $this->rankFor($rows, $user)];
    }

    /** Joueurs avec leurs points (0 sans point) et les deux critères de départage. */
    private function scored(QueryBuilder $points): EloquentBuilder
    {
        return User::query()
            ->leftJoinSub($points, 'points', 'points.user_id', '=', 'users.id')
            ->select(['users.id', 'users.name', 'users.pseudo', 'users.avatar_id', 'users.games_played'])
            ->selectRaw(self::SCORE.' as score')
            ->selectRaw(self::CORRECT_ANSWERS.' as correct_answers')
            ->selectRaw(self::RESPONSE_TIME.' as response_time');
    }

    /** Les invités jouent et marquent des points, mais n'entrent au classement qu'une fois leur compte sauvegardé. */
    private function withoutGuests(EloquentBuilder $query): EloquentBuilder
    {
        return $query->where('users.is_guest', false);
    }

    /** Rang de chaque ligne, suivant l'ordre du classement (le même départage que rankFor). */
    private function withRanks(LengthAwarePaginator $page): LengthAwarePaginator
    {
        $offset = ($page->currentPage() - 1) * $page->perPage();
        $page->getCollection()->transform(function (User $row, int $index) use ($offset): User {
            return $row->setAttribute('rank', $offset + $index + 1);
        });

        return $page;
    }

    /** @return array{rank: int|null, score: int} Un invité garde son score, sans rang. */
    private function rankFor(EloquentBuilder $rows, User $user): array
    {
        $userId = (int) $user->id;
        $current = (clone $rows)->where('users.id', $userId)->first();
        if (! $current) {
            return ['rank' => 0, 'score' => 0];
        }
        if ($user->is_guest) {
            return ['rank' => null, 'score' => (int) $current->score];
        }
        if ((int) $current->score === 0) {
            // Sans point, l'ordre ne départagerait que par l'ancienneté du compte : égalité après les joueurs classés.
            return ['rank' => $this->withoutGuests(clone $rows)->whereRaw(self::SCORE.' > 0')->count() + 1, 'score' => 0];
        }

        $ahead = $this->withoutGuests(clone $rows)->where(function (EloquentBuilder $query) use ($current, $userId): void {
            $query->whereRaw(self::SCORE.' > ?', [(int) $current->score])
                ->orWhere(function (EloquentBuilder $query) use ($current, $userId): void {
                    $query->whereRaw(self::SCORE.' = ?', [(int) $current->score])
                        ->where(function (EloquentBuilder $query) use ($current, $userId): void {
                            $query->whereRaw(self::CORRECT_ANSWERS.' > ?', [(int) $current->correct_answers])
                                ->orWhere(function (EloquentBuilder $query) use ($current, $userId): void {
                                    $query->whereRaw(self::CORRECT_ANSWERS.' = ?', [(int) $current->correct_answers])
                                        ->where(function (EloquentBuilder $query) use ($current, $userId): void {
                                            $query->whereRaw(self::RESPONSE_TIME.' < ?', [(int) $current->response_time])
                                                ->orWhere(function (EloquentBuilder $query) use ($current, $userId): void {
                                                    $query->whereRaw(self::RESPONSE_TIME.' = ?', [(int) $current->response_time])
                                                        ->where('users.id', '<', $userId);
                                                });
                                        });
                                });
                        });
                });
        });

        return [
            'rank' => $ahead->count() + 1,
            'score' => (int) $current->score,
        ];
    }
}
