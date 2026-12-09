<?php

use App\Http\Controllers\Api\AuthController as LegacyAuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\FriendChallengeController;
use App\Http\Controllers\Api\FriendshipController;
use App\Http\Controllers\Api\GameSessionController as LegacyGameSessionController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\LeaderboardController;
use App\Http\Controllers\Api\ProfileController as LegacyProfileController;
use App\Http\Controllers\Api\ProgressController;
use App\Http\Controllers\Api\QuizController;
use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ChestController;
use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\GameMapController;
use App\Http\Controllers\Api\V1\GameSessionController;
use App\Http\Controllers\Api\V1\GuestController;
use App\Http\Controllers\Api\V1\LeagueController;
use App\Http\Controllers\Api\V1\LifeController;
use App\Http\Controllers\Api\V1\OfflineCampaignController;
use App\Http\Controllers\Api\V1\PassportController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\QuestionAidController;
use App\Http\Controllers\Api\V1\QuestionReportController;
use App\Http\Controllers\Api\V1\StreakController;
use App\Http\Controllers\Api\V1\WeeklyLeagueController;
use Illuminate\Support\Facades\Route;

// Compatibility API used by the Flutter application.
Route::middleware('throttle:auth')->group(function (): void {
    Route::post('/auth/register', [LegacyAuthController::class, 'register']);
    Route::post('/auth/login', [LegacyAuthController::class, 'login']);
});

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function (): void {
    Route::get('/auth/me', [LegacyAuthController::class, 'me']);
    Route::post('/auth/logout', [LegacyAuthController::class, 'logout']);
    Route::get('/home', [HomeController::class, 'index']);
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/achievements', [ProgressController::class, 'achievements']);
    Route::middleware('registered')->get('/friends/invite', [ProgressController::class, 'invite']);
    Route::get('/quiz/questions', [QuizController::class, 'getQuestions']);
    Route::get('/quiz/offline-pack', [QuizController::class, 'offlinePack']);
    Route::post('/sessions', [LegacyGameSessionController::class, 'store']);
    Route::get('/sessions', [LegacyGameSessionController::class, 'index']);
    Route::get('/profile/stats', [LegacyProfileController::class, 'stats']);
    Route::get('/leaderboard/global', [LeaderboardController::class, 'global']);
    Route::get('/leaderboard/weekly', [LeaderboardController::class, 'weekly']);
    Route::get('/leaderboard/cities/{city}', [LeaderboardController::class, 'city']);
    Route::get('/leaderboard/friends', [LeaderboardController::class, 'friends']);
    Route::middleware('registered')->get('/friends', [FriendshipController::class, 'index']);
    Route::middleware('registered')->get('/friends/requests', [FriendshipController::class, 'requests']);
    Route::middleware('registered')->post('/friends/add', [FriendshipController::class, 'add']);
    Route::middleware('registered')->put('/friends/{id}/accept', [FriendshipController::class, 'accept']);
    Route::middleware('registered')->delete('/friends/{id}', [FriendshipController::class, 'destroy']);
    Route::middleware('registered')->get('/challenges', [FriendChallengeController::class, 'index']);
    Route::middleware('registered')->post('/challenges', [FriendChallengeController::class, 'store'])->middleware('throttle:start-game');
    Route::middleware('registered')->get('/challenges/{code}', [FriendChallengeController::class, 'show']);
    Route::middleware('registered')->post('/challenges/{code}/submit', [FriendChallengeController::class, 'submit'])->middleware('throttle:quiz-answer');
});

Route::prefix('v1')->group(function (): void {
    // Public : lu par l'app avant toute connexion (affichage de l'accueil).
    Route::get('/app-config', [AppConfigController::class, 'show'])->middleware('throttle:api')->name('api.v1.app-config');

    Route::middleware('throttle:auth')->group(function (): void {
        Route::post('/auth/register', [AuthController::class, 'register'])->name('api.v1.auth.register');
        Route::post('/auth/login', [AuthController::class, 'login'])->name('api.v1.auth.login');
        Route::post('/auth/google', [AuthController::class, 'google'])->name('api.v1.auth.google');
    });
    Route::post('/auth/guest', [GuestController::class, 'store'])->middleware('throttle:guest')->name('api.v1.auth.guest');

    Route::middleware('throttle:password-reset')->group(function (): void {
        Route::post('/auth/forgot-password', [PasswordController::class, 'forgot'])->name('api.v1.auth.password.forgot');
        Route::post('/auth/reset-password', [PasswordController::class, 'reset'])->name('api.v1.auth.password.reset');
        Route::post('/auth/email/verification-notification', [EmailVerificationController::class, 'resend'])->name('api.v1.auth.email.resend');
    });

    Route::middleware(['auth:sanctum', 'user.active', 'throttle:api'])->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        Route::post('/auth/guest/save', [GuestController::class, 'save'])->middleware('throttle:auth')->name('api.v1.auth.guest.save');
        Route::post('/auth/guest/save-google', [GuestController::class, 'saveWithGoogle'])->middleware('throttle:auth')->name('api.v1.auth.guest.save-google');
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])->name('api.v1.auth.logout-all');
        Route::get('/me', [ProfileController::class, 'me'])->name('api.v1.me');
        Route::put('/me', [ProfileController::class, 'updateMe'])->name('api.v1.me.update');
        Route::post('/devices', [DeviceTokenController::class, 'store'])->name('api.v1.devices.store');
        Route::delete('/devices', [DeviceTokenController::class, 'destroy'])->name('api.v1.devices.destroy');
        Route::put('/profile', [ProfileController::class, 'update'])->name('api.v1.profile.update');
        Route::put('/password', [PasswordController::class, 'update'])->middleware('throttle:auth')->name('api.v1.password.update');
        Route::delete('/account', [AccountController::class, 'destroy'])->middleware('throttle:auth')->name('api.v1.account.destroy');

        Route::get('/game/map', [GameMapController::class, 'map'])->name('api.v1.game.map');
        Route::get('/regions', [GameMapController::class, 'regions'])->name('api.v1.regions.index');
        Route::get('/regions/{region}', [GameMapController::class, 'showRegion'])->name('api.v1.regions.show');
        Route::get('/cities/{city}', [GameMapController::class, 'showCity'])->name('api.v1.cities.show');
        Route::get('/levels/{level}', [GameMapController::class, 'showLevel'])->name('api.v1.levels.show');

        Route::post('/levels/{level}/start', [GameSessionController::class, 'start'])->middleware('throttle:start-game')->name('api.v1.levels.start');
        Route::get('/game-sessions/history', [GameSessionController::class, 'history'])->name('api.v1.game-sessions.history');
        Route::get('/game-sessions/{session}', [GameSessionController::class, 'show'])->name('api.v1.game-sessions.show');
        Route::post('/game-sessions/{session}/answer', [GameSessionController::class, 'answer'])->middleware('throttle:quiz-answer')->name('api.v1.game-sessions.answer');
        Route::post('/game-sessions/{session}/questions/{question}/hint', [QuestionAidController::class, 'hint'])->middleware('throttle:quiz-answer')->name('api.v1.game-sessions.hint');
        Route::post('/game-sessions/{session}/questions/{question}/skip', [QuestionAidController::class, 'skip'])->middleware('throttle:quiz-answer')->name('api.v1.game-sessions.skip');
        Route::post('/game-sessions/{session}/finish', [GameSessionController::class, 'finish'])->name('api.v1.game-sessions.finish');
        Route::post('/game-sessions/{session}/abandon', [GameSessionController::class, 'abandon'])->name('api.v1.game-sessions.abandon');

        Route::get('/offline/cities/{city}/pack', [OfflineCampaignController::class, 'pack'])->name('api.v1.offline.city-pack');
        Route::post('/offline/game-sessions', [OfflineCampaignController::class, 'sync'])->name('api.v1.offline.game-sessions');

        Route::get('/lives', [LifeController::class, 'index'])->name('api.v1.lives');
        Route::get('/streak', [StreakController::class, 'show'])->name('api.v1.streak');

        Route::get('/league/current', [LeagueController::class, 'current'])->name('api.v1.league.current');
        Route::get('/league/ranking', [LeagueController::class, 'ranking'])->name('api.v1.league.ranking');

        // Parties de Ligue déjà jouées : lisibles même si la Ligue est désactivée depuis.
        Route::get('/league/games', [WeeklyLeagueController::class, 'history'])->name('api.v1.league.games.history');

        // Mode Ligue : saisons d'une semaine en groupes de joueurs. Fermé si désactivé dans l'admin, et aux invités.
        Route::middleware('league')->group(function (): void {
            Route::get('/league', [WeeklyLeagueController::class, 'show'])->name('api.v1.league.show');
            Route::post('/league/games', [WeeklyLeagueController::class, 'start'])->middleware('throttle:start-game')->name('api.v1.league.games.start');
            Route::post('/league/games/{game}/ready', [WeeklyLeagueController::class, 'ready'])->whereNumber('game')->middleware('throttle:quiz-answer')->name('api.v1.league.games.ready');
            Route::post('/league/games/{game}/questions/{question}/hint', [WeeklyLeagueController::class, 'hint'])->whereNumber(['game', 'question'])->middleware('throttle:quiz-answer')->name('api.v1.league.games.hint');
            Route::post('/league/games/{game}/answers',[WeeklyLeagueController::class, 'answer'])->whereNumber('game')->middleware('throttle:quiz-answer')->name('api.v1.league.games.answer');
            Route::post('/league/games/{game}/finish', [WeeklyLeagueController::class, 'finish'])->whereNumber('game')->name('api.v1.league.games.finish');
        });

        Route::get('/chests', [ChestController::class, 'index'])->name('api.v1.chests.index');
        Route::post('/chests/{userChest}/open', [ChestController::class, 'open'])->middleware('throttle:open-chest')->name('api.v1.chests.open');

        Route::get('/collection', [CollectionController::class, 'index'])->name('api.v1.collection.index');
        Route::get('/collection/personalities', [CollectionController::class, 'personalities'])->name('api.v1.collection.personalities');
        Route::get('/collection/monuments', [CollectionController::class, 'monuments'])->name('api.v1.collection.monuments');
        Route::get('/collection/traditions', [CollectionController::class, 'traditions'])->name('api.v1.collection.traditions');

        Route::get('/passport', [PassportController::class, 'index'])->name('api.v1.passport');

        Route::post('/questions/{question}/report', [QuestionReportController::class, 'store'])->middleware('throttle:report-question')->name('api.v1.questions.report');
    });
});

Route::fallback(fn () => response()->json(['success' => false, 'message' => 'Route non trouvée', 'errors' => (object) []], 404));
