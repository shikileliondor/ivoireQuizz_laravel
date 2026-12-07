<?php

namespace Tests\Feature\Api;

use App\Models\GameplaySetting;
use App\Models\User;
use App\Services\Auth\GoogleAuthService;
use App\Services\Game\ProgressionService;
use App\Services\Game\RewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Cadeau de bienvenue : 300 pièces (réglable dans l'admin), une seule fois, à la création du compte. */
class WelcomeCoinsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = ['password' => 'password123', 'password_confirmation' => 'password123'];

    public function test_every_signup_route_gives_the_welcome_coins_once(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Awa', 'username' => 'awa', 'email' => 'awa@test.com', ...self::PASSWORD])
            ->assertCreated()->assertJsonPath('data.user.coins', 300);

        $this->postJson('/api/auth/register', ['pseudo' => 'Yao', 'email' => 'yao@test.com', ...self::PASSWORD])
            ->assertCreated()->assertJsonPath('data.user.coins', 300);

        $this->fakeGoogle();
        $this->postJson('/api/v1/auth/google', ['id_token' => 'a.b.c'])->assertOk()->assertJsonPath('data.created', true);
        // Une reconnexion Google ne repaie pas.
        $this->postJson('/api/v1/auth/google', ['id_token' => 'a.b.c'])->assertOk()->assertJsonPath('data.created', false);

        $this->assertSame([300, 300, 300], User::query()->orderBy('id')->pluck('coins')->map(fn ($coins): int => (int) $coins)->all());
        $this->assertSame(3, \App\Models\RewardTransaction::query()->where('source_type', 'welcome')->count());
    }

    public function test_the_gift_follows_the_admin_setting_and_is_never_paid_twice(): void
    {
        GameplaySetting::query()->create(['key' => 'welcome_coins', 'value' => '0']);
        $this->postJson('/api/v1/auth/register', ['name' => 'Awa', 'username' => 'awa', 'email' => 'awa@test.com', ...self::PASSWORD])
            ->assertCreated()->assertJsonPath('data.user.coins', 0);

        GameplaySetting::query()->where('key', 'welcome_coins')->update(['value' => '500']);
        $user = User::factory()->create(['coins' => 0]);
        $this->assertSame(500, app(RewardService::class)->addWelcomeCoins($user));
        $this->assertSame(0, app(RewardService::class)->addWelcomeCoins($user));
        $this->assertSame(500, (int) $user->fresh()->coins);
    }

    private function fakeGoogle(): void
    {
        config(['services.google.client_id' => 'test-client-id']);
        $service = Mockery::mock(GoogleAuthService::class, [app(ProgressionService::class), app(RewardService::class)])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('verifyIdToken')->andReturn((object) ['sub' => 'google-1', 'email' => 'aminata@gmail.com', 'email_verified' => true, 'given_name' => 'Aminata']);
        $this->app->instance(GoogleAuthService::class, $service);
    }
}
