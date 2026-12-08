<?php

namespace App\Services\Auth;

use App\Enums\UserStatus;
use App\Exceptions\Auth\GuestAccountException;
use App\Models\User;
use App\Models\UserLife;
use App\Models\UserStreak;
use App\Services\Game\ProgressionService;
use App\Services\Game\RewardService;
use App\Support\Pseudo;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class GoogleAuthService
{
    public function __construct(private ProgressionService $progression, private RewardService $rewards) {}

    /**
     * Sauvegarde un invité avec son compte Google. Si ce compte Google (ou son e-mail) existe déjà, on ne
     * fusionne pas : l'app propose de s'y connecter.
     *
     * @return array{user: User, welcome_coins: int}
     */
    public function saveGuest(User $guest, string $idToken): array
    {
        $claims = $this->verifiedClaims($idToken);

        return DB::transaction(function () use ($guest, $claims): array {
            $user = User::query()->lockForUpdate()->findOrFail($guest->id);
            if (! $user->is_guest) {
                throw GuestAccountException::alreadySaved();
            }
            $taken = User::query()->whereKeyNot($user->id)
                ->where(fn ($query) => $query->where('google_id', $claims['sub'])->orWhere('email', mb_strtolower($claims['email'])))
                ->exists();
            if ($taken) {
                throw GuestAccountException::accountExists();
            }
            $user->forceFill([
                'email' => mb_strtolower($claims['email']),
                'google_id' => $claims['sub'],
                'email_verified_at' => now(),
                'is_guest' => false,
            ])->save();

            return ['user' => $user->refresh(), 'welcome_coins' => $this->rewards->addWelcomeCoins($user)];
        });
    }

    /** @return array<string, mixed> */
    private function verifiedClaims(string $idToken): array
    {
        $clientId = (string) config('services.google.client_id');
        if ($clientId === '') {
            throw new RuntimeException('Google client ID is not configured.');
        }

        $claims = (array) $this->verifyIdToken($idToken, $clientId);

        if (empty($claims['sub'])
            || empty($claims['email'])
            || ! filter_var($claims['email'], FILTER_VALIDATE_EMAIL)
            || ! in_array($claims['email_verified'] ?? false, [true, 'true', 1, '1'], true)) {
            throw new InvalidArgumentException('Le jeton Google ne contient pas une identité vérifiée.');
        }

        return $claims;
    }

    /** @return array{user: User, token: string, created: bool} */
    public function authenticate(string $idToken): array
    {
        $claims = $this->verifiedClaims($idToken);

        return DB::transaction(function () use ($claims): array {
            $user = User::query()->where('google_id', $claims['sub'])->first();

            if (! $user) {
                $user = User::query()->where('email', mb_strtolower($claims['email']))->first();
            }

            $created = false;
            if (! $user) {
                // Pseudo fixé à la création seulement : les connexions suivantes ne le touchent plus.
                $pseudo = Pseudo::clean($claims['given_name'] ?? null) ?? Pseudo::fromName($claims['name'] ?? null);

                $user = User::query()->create([
                    'name' => mb_substr((string) ($claims['name'] ?? 'Utilisateur Google'), 0, 100),
                    'pseudo' => $pseudo,
                    'email' => mb_strtolower($claims['email']),
                    'google_id' => $claims['sub'],
                    'password' => Hash::make(Str::random(64)),
                    'friend_code' => User::generateFriendCode(),
                    'status' => UserStatus::Active,
                    'email_verified_at' => now(),
                    'last_activity_date' => today(),
                ]);

                if ($pseudo === null) {
                    // Sans prénom Google, le nom de repli « Utilisateur Google » ne doit pas servir de pseudo.
                    $user->forceFill(['pseudo' => Pseudo::fallback((int) $user->id)])->save();
                }

                $this->progression->initializeForUser($user);
                UserLife::query()->firstOrCreate(['user_id' => $user->id], ['lives' => 5, 'max_lives' => 5]);
                UserStreak::query()->firstOrCreate(['user_id' => $user->id], [
                    'current_streak' => 0,
                    'longest_streak' => 0,
                    'streak_freezes' => 0,
                ]);
                $this->rewards->addWelcomeCoins($user);
                $created = true;
            } elseif ($user->google_id === null) {
                $user->forceFill(['google_id' => $claims['sub'], 'email_verified_at' => $user->email_verified_at ?? now()])->save();
            }

            if ($user->status !== UserStatus::Active) {
                throw new InvalidArgumentException('Ce compte n’est pas actif.');
            }

            $user->forceFill(['last_login_at' => now(), 'last_activity_date' => today()])->save();

            return [
                'user' => $user->refresh(),
                'token' => $user->createToken('mobile')->plainTextToken,
                'created' => $created,
            ];
        });
    }

    protected function verifyIdToken(string $idToken, string $clientId): object
    {
        if (count(explode('.', $idToken)) !== 3) {
            throw new InvalidArgumentException('Malformed Google ID token.');
        }

        $jwks = Cache::store('file')->remember('google:oidc:jwks', now()->addHour(), function (): array {
            $response = Http::timeout(5)->get('https://www.googleapis.com/oauth2/v3/certs');
            if (! $response->successful()) {
                throw new RuntimeException('Google signing certificates could not be fetched.');
            }

            return $response->json();
        });

        try {
            $claims = JWT::decode($idToken, JWK::parseKeySet($jwks));
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Invalid Google ID token.', previous: $exception);
        }

        $audiences = is_array($claims->aud ?? null) ? $claims->aud : [$claims->aud ?? null];
        if (! in_array($clientId, $audiences, true)
            || ! in_array($claims->iss ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            || (count($audiences) > 1 && ($claims->azp ?? null) !== $clientId)) {
            throw new InvalidArgumentException('Google ID token claims do not match this application.');
        }

        return $claims;
    }
}
