<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Game\InvalidAnswerException;
use App\Exceptions\Game\InvalidGameSessionException;
use App\Exceptions\Game\LevelLockedException;
use App\Exceptions\Game\NotEnoughLivesException;
use App\Exceptions\Game\QuestionAlreadyAnsweredException;
use App\Http\Controllers\Api\V1\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Game\SyncOfflineGameRequest;
use App\Models\City;
use App\Services\Game\OfflineCampaignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class OfflineCampaignController extends Controller
{
    use ApiResponse;

    public function pack(Request $request, City $city, OfflineCampaignService $offline): JsonResponse
    {
        try {
            return $this->success('Ville téléchargée pour le jeu hors ligne.', $offline->pack($request->user(), $city));
        } catch (LevelLockedException) {
            return $this->error('Cette ville n’est pas encore débloquée.', ['reason' => 'city_locked'], 422);
        }
    }

    /**
     * 201 : partie enregistrée ; 200 : déjà reçue (renvoi après coupure, rien n'est repayé) ;
     * 422 avec errors.reason : partie refusée, l'app la retire de sa file d'attente.
     */
    public function sync(SyncOfflineGameRequest $request, OfflineCampaignService $offline): JsonResponse
    {
        $data = $request->validated();
        $data['played_at'] = Carbon::parse($data['played_at'])->setTimezone(config('app.timezone'));

        try {
            [$session, $alreadySynced] = $offline->replay($request->user(), $data);
        } catch (LevelLockedException) {
            return $this->error('Ce niveau n’était pas débloqué.', ['reason' => 'level_locked'], 422);
        } catch (NotEnoughLivesException) {
            return $this->error('Plus de vie pour cette partie.', ['reason' => 'no_lives'], 422);
        } catch (InvalidAnswerException|InvalidGameSessionException|QuestionAlreadyAnsweredException|InvalidArgumentException $e) {
            // Une panne (base, réseau) reste une 500 : l'app garde alors la partie et réessaie.
            Log::warning('offline game sync refused', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return $this->error('Cette partie ne peut pas être enregistrée.', ['reason' => 'invalid_game'], 422);
        }

        return $this->success($alreadySynced ? 'Partie déjà enregistrée.' : 'Partie enregistrée.', [
            'id' => $session->id,
            'client_id' => $session->client_uuid,
            'level_id' => $session->level_id,
            'status' => $session->status,
            'score' => (int) $session->score,
            'accuracy' => (float) $session->accuracy,
            'correct_answers' => (int) $session->correct_answers,
            'wrong_answers' => (int) $session->wrong_answers,
            'rewards' => ['xp' => (int) $session->xp_earned, 'coins' => (int) $session->coins_earned, 'gems' => (int) $session->gems_earned],
            'finished_at' => $session->finished_at?->toISOString(),
            'already_synced' => $alreadySynced,
        ], $alreadySynced ? 200 : 201);
    }
}
