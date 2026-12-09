<?php

namespace App\Services\Auth;

use App\Enums\UserStatus;
use App\Exceptions\Auth\AccountInactiveException;
use App\Exceptions\Auth\GuestAccountException;
use App\Support\Pseudo;
use App\Models\User;
use App\Models\UserLife;
use App\Models\UserStreak;
use App\Services\Game\ProgressionService;
use App\Services\Game\RewardService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuthService
{
    public const GUEST_REQUEST_MINUTES = 15;

    public function __construct(private ProgressionService $progression, private RewardService $rewards) {}

    /**
     * Compte invité : on joue tout de suite, sans e-mail ni mot de passe. Le jeton est sa seule clé ;
     * le cadeau de bienvenue attend la sauvegarde du compte.
     *
     * Avec une clé de requête (en-tête Idempotency-Key) : si l'app n'a pas reçu la réponse et réessaie avec la
     * même clé, elle retrouve le même invité au lieu d'en créer un second, pendant GUEST_REQUEST_MINUTES minutes.
     *
     * @return array{user: User, token: string}
     */
    public function createGuest(?string $requestKey = null): array
    {
        if ($requestKey === null) {
            return $this->newGuest();
        }
        $cacheKey = 'guest-request:'.hash('sha256', $requestKey);

        // Le verrou couvre la requête lente encore en cours : la seconde attend sa fin puis reprend son invité.
        return Cache::lock($cacheKey.':lock', 60)->block(20, function () use ($cacheKey): array {
            $guestId = Cache::get($cacheKey);
            $guest = $guestId === null ? null : User::query()->whereKey($guestId)
                ->where('is_guest', true)->where('status', UserStatus::Active)->first();
            if ($guest === null) {
                $result = $this->newGuest();
                Cache::put($cacheKey, $result['user']->id, now()->addMinutes(self::GUEST_REQUEST_MINUTES));

                return $result;
            }

            return DB::transaction(function () use ($guest): array {
                // Le jeton de la première réponse n'est jamais arrivé : il est remplacé, l'invité garde un seul jeton.
                $guest->tokens()->delete();
                $guest->forceFill(['last_login_at' => now()])->save();

                return ['user' => $guest->refresh(), 'token' => $guest->createToken('mobile')->plainTextToken];
            });
        });
    }

    /** @return array{user: User, token: string} */
    private function newGuest(): array
    {
        return DB::transaction(function (): array {
            $user = new User;
            $user->forceFill([
                'name' => 'Joueur',
                'email' => null,
                'password' => null,
                'is_guest' => true,
                'friend_code' => User::generateFriendCode(),
                'status' => UserStatus::Active,
                'last_activity_date' => today(),
                'last_login_at' => now(),
            ])->save();
            $pseudo = Pseudo::fallback((int) $user->id);
            $user->forceFill(['name' => $pseudo, 'pseudo' => $pseudo])->save();

            $this->initializeGame($user);

            return ['user' => $user->refresh(), 'token' => $user->createToken('mobile')->plainTextToken];
        });
    }

    /**
     * Sauvegarde un invité avec un e-mail : le même compte devient un compte normal et garde tout.
     *
     * @param  array{email: string, password: string, pseudo?: string|null}  $data
     * @return array{user: User, welcome_coins: int}
     */
    public function saveGuest(User $guest, array $data): array
    {
        $result = DB::transaction(function () use ($guest, $data): array {
            $user = User::query()->lockForUpdate()->findOrFail($guest->id);
            if (! $user->is_guest) {
                throw GuestAccountException::alreadySaved();
            }
            $user->forceFill(array_filter([
                'email' => mb_strtolower($data['email']),
                'password' => Hash::make($data['password']),
                'pseudo' => $data['pseudo'] ?? null,
                'is_guest' => false,
            ], fn ($value): bool => $value !== null))->save();

            return ['user' => $user, 'welcome_coins' => $this->rewards->addWelcomeCoins($user)];
        });

        try {
            $result['user']->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            Log::warning('Échec de programmation de la vérification email.', ['user_id' => $result['user']->id, 'exception' => $exception::class]);
        }

        return ['user' => $result['user']->refresh(), 'welcome_coins' => $result['welcome_coins']];
    }

    private function initializeGame(User $user): void
    {
        $this->progression->initializeForUser($user);
        UserLife::query()->firstOrCreate(['user_id' => $user->id], ['lives' => 5, 'max_lives' => 5]);
        UserStreak::query()->firstOrCreate(['user_id' => $user->id], ['current_streak' => 0, 'longest_streak' => 0, 'streak_freezes' => 0]);
    }

    /**
     * @param  array{name?: string|null, pseudo?: string|null, username: string, email: string, phone?: string|null, password: string}  $data
     * @return array{user: User, token: string}
     */
    public function register(array $data): array
    {
        $result = DB::transaction(function () use ($data): array {
            $pseudo = $data['pseudo'] ?? null;

            // Sans pseudo, User::booted() le déduit du premier mot de « name ».
            $user = User::query()->create([
                'name' => $data['name'] ?? $pseudo,
                'pseudo' => $pseudo,
                'username' => mb_strtolower($data['username']),
                'email' => mb_strtolower($data['email']),
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make($data['password']),
                'friend_code' => User::generateFriendCode(),
                'status' => UserStatus::Active,
                'last_activity_date' => today(),
            ]);

            $this->progression->initializeForUser($user);
            UserLife::query()->firstOrCreate(['user_id' => $user->id], ['lives' => 5, 'max_lives' => 5]);
            UserStreak::query()->firstOrCreate(['user_id' => $user->id], ['current_streak' => 0, 'longest_streak' => 0, 'streak_freezes' => 0]);
            $this->rewards->addWelcomeCoins($user);

            return [
                'user' => $user->refresh(),
                'token' => $user->createToken('mobile')->plainTextToken,
            ];
        });

        try {
            $result['user']->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            Log::warning('Échec de programmation de la vérification email.', [
                'user_id' => $result['user']->id,
                'exception' => $exception::class,
            ]);
        }

        return $result;
    }

    /** @return array{user: User, token: string} */
    public function login(string $email, string $password): array
    {
        $user = User::query()->where('email', mb_strtolower($email))->first();

        if (! $user || ! Hash::check($password, (string) $user->password)) {
            throw new AuthenticationException('Identifiants invalides.');
        }

        if ($user->status !== UserStatus::Active) {
            throw new AccountInactiveException('Ce compte n’est pas actif.');
        }

        if (Hash::needsRehash((string) $user->password)) {
            $user->forceFill(['password' => Hash::make($password)]);
        }

        $user->forceFill([
            'last_login_at' => now(),
            'last_activity_date' => today(),
        ])->save();

        return [
            'user' => $user->refresh(),
            'token' => $user->createToken('mobile')->plainTextToken,
        ];
    }
}
