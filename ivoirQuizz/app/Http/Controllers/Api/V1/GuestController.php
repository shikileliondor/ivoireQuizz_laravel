<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Auth\GuestAccountException;
use App\Http\Controllers\Api\V1\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use App\Services\Auth\AuthService;
use App\Services\Auth\GoogleAuthService;
use App\Support\PasswordRule;
use App\Support\Pseudo;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/** Mode invité : jouer d'abord (POST /auth/guest), sauvegarder son compte ensuite. */
class GuestController extends Controller
{
    use ApiResponse;

    public function store(Request $request, AuthService $service): JsonResponse
    {
        // Facultative : l'app la garde jusqu'à la réponse et la renvoie si elle réessaie (délai dépassé).
        $requestKey = trim((string) $request->header('Idempotency-Key', ''));
        if ($requestKey !== '' && preg_match('/^[A-Za-z0-9_-]{16,128}$/', $requestKey) !== 1) {
            return $this->error('Clé de requête invalide.', [
                'idempotency_key' => ['La clé doit compter 16 à 128 caractères : lettres, chiffres, - ou _.'],
            ], 422);
        }

        try {
            $result = $service->createGuest($requestKey === '' ? null : $requestKey);
        } catch (LockTimeoutException) {
            return $this->error('Ton compte est en cours de création. Réessaie dans un instant.', ['reason' => 'request_in_progress'], 409);
        }

        return $this->success('Compte invité créé.', [
            'user' => new UserResource($result['user']),
            'token' => $result['token'],
            'token_type' => 'Bearer',
        ], 201);
    }

    public function save(Request $request, AuthService $service): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:191', 'unique:users,email'],
            'password' => PasswordRule::rules($request),
            'pseudo' => ['nullable', ...Pseudo::rules()],
        ], Pseudo::messages());

        try {
            return $this->saved($service->saveGuest($request->user(), $validated));
        } catch (GuestAccountException $exception) {
            return $this->refused($exception);
        }
    }

    public function saveWithGoogle(Request $request, GoogleAuthService $service): JsonResponse
    {
        $validated = $request->validate(['id_token' => ['required', 'string', 'max:8192']]);

        try {
            return $this->saved($service->saveGuest($request->user(), $validated['id_token']));
        } catch (GuestAccountException $exception) {
            return $this->refused($exception);
        } catch (InvalidArgumentException) {
            return $this->error('Jeton Google invalide.', [], 401);
        } catch (Throwable $exception) {
            Log::warning('Échec de sauvegarde Google.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->error('La connexion Google est temporairement indisponible.', [], 503);
        }
    }

    /** @param  array{user: \App\Models\User, welcome_coins: int}  $result */
    private function saved(array $result): JsonResponse
    {
        return $this->success('Compte sauvegardé.', [
            'user' => new UserResource($result['user']),
            'welcome_coins' => $result['welcome_coins'],
        ]);
    }

    private function refused(GuestAccountException $exception): JsonResponse
    {
        return $this->error($exception->getMessage(), ['reason' => $exception->reason], 409);
    }
}
