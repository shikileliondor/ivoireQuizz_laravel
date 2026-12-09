<?php

namespace App\Services\Game;

use App\Models\GameSession;
use App\Models\User;
use App\Models\WeeklyLeagueGame;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Une seule définition des parties et des points, lue par les classements, le profil, les badges et les objectifs.
 *
 * Partie terminée : partie rapide, quiz du jour ou étape de Campagne jouée jusqu'au bout (gagnée ou perdue),
 * et partie de Ligue terminée avec au moins une réponse. Les défis entre amis gardent leurs propres compteurs.
 *
 * Points d'une semaine (lundi-dimanche, fuseau de l'app : UTC, même heure qu'Abidjan) : pour chaque question,
 * les meilleurs points obtenus cette semaine en partie rapide, quiz du jour ou Campagne (une question rejouée
 * ne rapporte pas deux fois), plus les points de Ligue versés au classement de la Ligue. Points du classement
 * général : la somme de toutes les semaines.
 */
class PlayerStatsService
{
    /** Parties allées au bout ; une partie abandonnée ou en cours ne compte pas. */
    public const FINISHED_SESSION_STATUSES = ['completed', 'failed'];

    /** Lundi servant de repère pour numéroter les semaines en SQL. */
    private const WEEK_EPOCH = '2000-01-03';

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} Semaine en cours : [lundi 00:00, lundi suivant 00:00[ */
    public function currentWeek(): array
    {
        $start = CarbonImmutable::now()->startOfWeek(CarbonInterface::MONDAY);

        return [$start, $start->addWeek()];
    }

    /**
     * Points de chaque joueur sur la période [$from, $to[ (toujours depuis le début si $from est null).
     * Colonnes : user_id, score, correct_answers (réponses qui ont rapporté des points), response_time
     * (somme de leurs temps de réponse, en secondes) ; les deux dernières départagent les égalités.
     *
     * @param  list<int>|null  $userIds  null : tous les joueurs
     */
    public function points(?CarbonInterface $from = null, ?CarbonInterface $to = null, ?array $userIds = null): QueryBuilder
    {
        $questionKey = 'COALESCE(questions.source_key, CAST(questions.id AS CHAR))';
        $sessions = DB::table('game_session_answers as answers')
            ->join('game_sessions as sessions', 'sessions.id', '=', 'answers.game_session_id')
            ->join('questions', 'questions.id', '=', 'answers.question_id')
            ->whereIn('sessions.status', self::FINISHED_SESSION_STATUSES)
            ->whereNotNull('sessions.finished_at')
            ->where('answers.points_earned', '>', 0)
            ->when($from, fn (QueryBuilder $query) => $query->where('sessions.finished_at', '>=', $from))
            ->when($to, fn (QueryBuilder $query) => $query->where('sessions.finished_at', '<', $to))
            ->when($userIds !== null, fn (QueryBuilder $query) => $query->whereIn('sessions.user_id', $userIds))
            ->select('sessions.user_id')
            ->selectRaw('MAX(answers.points_earned) as points')
            ->selectRaw('1 as answers')
            ->selectRaw('MIN(answers.response_time) as response_time')
            ->groupBy('sessions.user_id')
            ->groupByRaw($this->weekNumber('sessions.finished_at'))
            ->groupByRaw($questionKey);

        // league_points vaut 0 pour une partie close après la fin de sa saison : ses réponses n'ont rien versé.
        $league = DB::table('weekly_league_answers as answers')
            ->join('weekly_league_games as games', 'games.id', '=', 'answers.game_id')
            ->where('games.status', WeeklyLeagueGame::FINISHED)
            ->where('games.league_points', '>', 0)
            ->where('answers.points', '>', 0)
            ->when($from, fn (QueryBuilder $query) => $query->where('answers.answered_at', '>=', $from))
            ->when($to, fn (QueryBuilder $query) => $query->where('answers.answered_at', '<', $to))
            ->when($userIds !== null, fn (QueryBuilder $query) => $query->whereIn('games.user_id', $userIds))
            ->select('games.user_id')
            ->selectRaw('answers.points as points')
            ->selectRaw('1 as answers')
            ->selectRaw($this->secondsFromMs('answers.time_ms').' as response_time');

        // Chrono partagé : points des secondes restantes, comptés à la fin de la partie (sans réponse associée).
        $timeBonus = DB::table('weekly_league_games as games')
            ->where('games.status', WeeklyLeagueGame::FINISHED)
            ->where('games.league_points', '>', 0)
            ->where('games.time_bonus_points', '>', 0)
            ->when($from, fn (QueryBuilder $query) => $query->where('games.finished_at', '>=', $from))
            ->when($to, fn (QueryBuilder $query) => $query->where('games.finished_at', '<', $to))
            ->when($userIds !== null, fn (QueryBuilder $query) => $query->whereIn('games.user_id', $userIds))
            ->select('games.user_id')
            ->selectRaw('games.time_bonus_points as points')
            ->selectRaw('0 as answers')
            ->selectRaw('0 as response_time');

        return DB::query()
            ->fromSub($sessions->unionAll($league)->unionAll($timeBonus), 'scored_answers')
            ->select('user_id')
            ->selectRaw('SUM(points) as score')
            ->selectRaw('SUM(answers) as correct_answers')
            ->selectRaw('SUM(COALESCE(response_time, 0)) as response_time')
            ->groupBy('user_id');
    }

    /**
     * Points du classement général de chaque joueur demandé, 0 s'il n'en a pas.
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    public function totals(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $scores = $this->points(userIds: $userIds)->pluck('score', 'user_id');

        return collect($userIds)->mapWithKeys(fn (int $id): array => [$id => (int) ($scores[$id] ?? 0)])->all();
    }

    /** Parties rapides, quiz du jour et étapes de Campagne terminées par le joueur. */
    public function finishedSessions(User $user): EloquentBuilder
    {
        return GameSession::query()->where('game_sessions.user_id', $user->id)->whereIn('game_sessions.status', self::FINISHED_SESSION_STATUSES);
    }

    /** Parties de Ligue terminées avec au moins une réponse (une partie ouverte puis laissée vide ne compte pas). */
    public function finishedLeagueGames(User $user): EloquentBuilder
    {
        return WeeklyLeagueGame::query()->where('weekly_league_games.user_id', $user->id)
            ->where('weekly_league_games.status', WeeklyLeagueGame::FINISHED)
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')->from('weekly_league_answers')
                ->whereColumn('weekly_league_answers.game_id', 'weekly_league_games.id')
                ->whereNotNull('weekly_league_answers.answered_at'));
    }

    /**
     * Totaux de toutes les parties terminées, tous modes confondus. Une question de Ligue laissée sans
     * réponse compte comme fausse, comme dans la partie elle-même.
     *
     * @return array{games: int, correct_answers: int, total_questions: int, best_score: int, perfect: bool}
     */
    public function summary(User $user): array
    {
        $sessions = $this->finishedSessions($user)
            ->selectRaw('COUNT(*) as games')
            ->selectRaw('COALESCE(SUM(correct_answers), 0) as correct_answers')
            ->selectRaw('COALESCE(SUM(total_questions), 0) as total_questions')
            ->selectRaw('COALESCE(MAX(score), 0) as best_score')
            ->selectRaw('COALESCE(SUM(CASE WHEN total_questions > 0 AND correct_answers = total_questions THEN 1 ELSE 0 END), 0) as perfect')
            ->toBase()->first();
        $league = $this->finishedLeagueGames($user)
            ->selectRaw('COUNT(*) as games')
            ->selectRaw('COALESCE(SUM(correct_answers), 0) as correct_answers')
            ->selectRaw('COALESCE(SUM(total_questions), 0) as total_questions')
            ->selectRaw('COALESCE(MAX(league_points), 0) as best_score')
            ->selectRaw('COALESCE(SUM(CASE WHEN total_questions > 0 AND correct_answers = total_questions THEN 1 ELSE 0 END), 0) as perfect')
            ->toBase()->first();

        return [
            'games' => (int) $sessions->games + (int) $league->games,
            'correct_answers' => (int) $sessions->correct_answers + (int) $league->correct_answers,
            'total_questions' => (int) $sessions->total_questions + (int) $league->total_questions,
            'best_score' => max((int) $sessions->best_score, (int) $league->best_score),
            'perfect' => (int) $sessions->perfect + (int) $league->perfect > 0,
        ];
    }

    /** Parties terminées sur [$from, $to[, tous modes confondus. */
    public function gamesBetween(User $user, CarbonInterface $from, CarbonInterface $to): int
    {
        return $this->finishedSessions($user)->where('game_sessions.finished_at', '>=', $from)->where('game_sessions.finished_at', '<', $to)->count()
            + $this->finishedLeagueGames($user)->where('weekly_league_games.finished_at', '>=', $from)
                ->where('weekly_league_games.finished_at', '<', $to)->count();
    }

    /**
     * Réussite par catégorie, tous modes confondus, la catégorie la plus jouée d'abord. Une partie de Ligue
     * mêle plusieurs catégories : elle compte dans chacune, avec les seules questions de cette catégorie.
     *
     * @return Collection<int, array{id: int, name: string, games_played: int, correct_answers: int, total_questions: int, best_score: int, success_rate: float}>
     */
    public function byCategory(User $user): Collection
    {
        $sessions = $this->finishedSessions($user)
            ->join('categories', 'categories.id', '=', 'game_sessions.category_id')
            ->groupBy('categories.id', 'categories.name')
            ->select(['categories.id', 'categories.name'])
            ->selectRaw('COUNT(game_sessions.id) as games_played')
            ->selectRaw('COALESCE(SUM(game_sessions.correct_answers), 0) as correct_answers')
            ->selectRaw('COALESCE(SUM(game_sessions.total_questions), 0) as total_questions')
            ->selectRaw('COALESCE(MAX(game_sessions.score), 0) as best_score')
            ->toBase()->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'games_played' => (int) $row->games_played,
                'correct_answers' => (int) $row->correct_answers,
                'total_questions' => (int) $row->total_questions,
                'best_score' => (int) $row->best_score,
            ]);

        $league = DB::table('weekly_league_answers as answers')
            ->joinSub($this->finishedLeagueGames($user)->select('weekly_league_games.id')->toBase(), 'games', 'games.id', '=', 'answers.game_id')
            ->join('questions', 'questions.id', '=', 'answers.question_id')
            ->join('categories', 'categories.id', '=', 'questions.category_id')
            ->get(['answers.game_id', 'categories.id', 'categories.name', 'answers.is_correct', 'answers.points'])
            ->groupBy('id')
            ->map(fn (Collection $rows): array => [
                'id' => (int) $rows->first()->id,
                'name' => (string) $rows->first()->name,
                'games_played' => $rows->pluck('game_id')->unique()->count(),
                'correct_answers' => $rows->filter(fn (object $row): bool => (bool) $row->is_correct)->count(),
                'total_questions' => $rows->count(),
                'best_score' => (int) $rows->groupBy('game_id')->map(fn (Collection $game): int => (int) $game->sum('points'))->max(),
            ]);

        return $sessions->concat($league->values())
            ->groupBy('id')
            ->map(function (Collection $parts): array {
                $correct = (int) $parts->sum('correct_answers');
                $total = (int) $parts->sum('total_questions');

                return [
                    'id' => $parts->first()['id'],
                    'name' => $parts->first()['name'],
                    'games_played' => (int) $parts->sum('games_played'),
                    'correct_answers' => $correct,
                    'total_questions' => $total,
                    'best_score' => (int) $parts->max('best_score'),
                    'success_rate' => $total > 0 ? round($correct / $total * 100, 2) : 0.0,
                ];
            })
            ->sortBy([['games_played', 'desc'], ['id', 'asc']])
            ->values();
    }

    /** Numéro de la semaine (lundi-dimanche) d'une date, le même sous MySQL et sous SQLite (tests). */
    private function weekNumber(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "CAST((julianday(date({$column})) - julianday('".self::WEEK_EPOCH."')) / 7 AS INTEGER)"
            : "FLOOR(DATEDIFF({$column}, '".self::WEEK_EPOCH."') / 7)";
    }

    /** Millisecondes arrondies en secondes entières, comme les temps des autres modes (départage du classement). */
    private function secondsFromMs(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(ROUND(COALESCE({$column}, 0) / 1000.0) AS INTEGER)"
            : "CAST(ROUND(COALESCE({$column}, 0) / 1000) AS UNSIGNED)";
    }
}
