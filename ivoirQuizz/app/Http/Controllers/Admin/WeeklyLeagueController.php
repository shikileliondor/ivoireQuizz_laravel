<?php

namespace App\Http\Controllers\Admin;

use App\Enums\LeagueDivision;
use App\Http\Controllers\Controller;
use App\Models\GameplaySetting;
use App\Models\WeeklyLeagueGroup;
use App\Models\WeeklyLeaguePlayer;
use App\Models\WeeklyLeagueSeason;
use App\Services\League\LeagueSeasonService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Page « Ligue » : réglages du mode Ligue, saison en cours, groupes, clôture manuelle et historique. */
class WeeklyLeagueController extends Controller
{
    public function index(): View
    {
        $season = WeeklyLeagueSeason::query()->where('status', WeeklyLeagueSeason::ACTIVE)->latest('id')->first();

        return view('admin.league.index', [
            'settings' => GameplaySetting::section('league'),
            'season' => $season,
            ...$this->seasonDetail($season),
            'history' => WeeklyLeagueSeason::query()->where('status', WeeklyLeagueSeason::CLOSED)->withCount([
                'groups',
                'players',
                'players as promoted_count' => fn ($players) => $players->where('outcome', WeeklyLeaguePlayer::PROMOTED),
                'players as relegated_count' => fn ($players) => $players->where('outcome', WeeklyLeaguePlayer::RELEGATED),
            ])->latest('id')->paginate(15, ['*'], 'history'),
        ]);
    }

    public function season(WeeklyLeagueSeason $season): View
    {
        return view('admin.league.season', ['season' => $season, ...$this->seasonDetail($season)]);
    }

    public function group(WeeklyLeagueGroup $group, LeagueSeasonService $seasons): View
    {
        $group->load('season');
        $players = $group->ranking()->with('user:id,name,pseudo')->get()->values();
        [$up, $down] = $seasons->movements($group, $players->count());

        return view('admin.league.group', ['group' => $group, 'players' => $players, 'up' => $up, 'down' => $down]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'league_group_size' => ['required', 'integer', 'between:2,100'],
            'league_promotion_count' => ['required', 'integer', 'min:0'],
            'league_relegation_count' => ['required', 'integer', 'min:0'],
            'league_questions_per_game' => ['required', 'integer', 'between:1,30'],
            'league_start_seconds' => ['required', 'integer', 'between:5,120'],
            'league_bonus_seconds' => ['required', 'integer', 'between:0,60'],
            'league_points_per_correct' => ['required', 'integer', 'between:0,1000'],
            'league_points_per_second' => ['required', 'integer', 'between:0,100'],
            'league_hint_pause_seconds' => ['required', 'integer', 'between:0,30'],
        ], [], [
            'league_group_size' => 'taille des groupes',
            'league_promotion_count' => 'nombre de promus',
            'league_relegation_count' => 'nombre de relégués',
            'league_questions_per_game' => 'questions par partie',
            'league_start_seconds' => 'chrono de départ',
            'league_bonus_seconds' => 'secondes par bonne réponse',
            'league_points_per_correct' => 'points par bonne réponse',
            'league_points_per_second' => 'points par seconde restante',
            'league_hint_pause_seconds' => 'pause pendant un indice',
        ]);
        if ($validated['league_promotion_count'] + $validated['league_relegation_count'] > $validated['league_group_size']) {
            throw ValidationException::withMessages(['league_relegation_count' => 'Promus et relégués ensemble ne peuvent pas dépasser la taille des groupes.']);
        }

        $values = $validated;
        // Seulement si le champ est envoyé : un onglet ouvert avant l'ajout du réglage ne change pas la visibilité.
        if ($request->has('league_enabled')) {
            $values['league_enabled'] = $request->boolean('league_enabled');
        }
        foreach ($values as $key => $value) {
            GameplaySetting::query()->updateOrCreate(['key' => $key], ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value]);
        }

        return back()->with('success', 'Réglages de la Ligue enregistrés. Une partie déjà commencée garde ses règles ; un groupe déjà ouvert garde sa taille.');
    }

    public function close(LeagueSeasonService $seasons): RedirectResponse
    {
        $closed = $seasons->closeNow();

        return redirect()->route('admin.league.index')->with(
            $closed > 0 ? 'success' : 'error',
            $closed > 0 ? 'Saison clôturée : montées et descentes appliquées. Une nouvelle saison a commencé.' : 'Aucune saison en cours à clôturer.',
        );
    }

    /** Joueurs et groupes par division, et liste des groupes d'une saison. */
    private function seasonDetail(?WeeklyLeagueSeason $season): array
    {
        if (! $season) {
            return ['divisions' => [], 'groups' => null];
        }

        $groups = $season->groups()->selectRaw('division, count(*) as total')->groupBy('division')->pluck('total', 'division');
        $players = $season->players()->selectRaw('division, count(*) as total')->groupBy('division')->pluck('total', 'division');

        return [
            'divisions' => collect(LeagueDivision::cases())->map(fn (LeagueDivision $division): array => [
                'division' => $division,
                'groups' => (int) ($groups[$division->value] ?? 0),
                'players' => (int) ($players[$division->value] ?? 0),
            ])->all(),
            'groups' => $season->groups()->withCount('players')->withMax('players', 'points')->orderBy('id')->paginate(30, ['*'], 'groups'),
        ];
    }
}
