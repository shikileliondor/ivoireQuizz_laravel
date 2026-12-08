<?php

namespace Tests\Feature\Api;

use App\Models\GameSession;
use App\Models\User;
use App\Services\Auth\GoogleAuthService;
use App\Services\Game\ProgressionService;
use App\Services\Game\RewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/** Mode invité : jouer d'abord, sauvegarder son compte ensuite (même compte, rien n'est perdu). */
class GuestAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_plays_at_once_without_gift_and_without_friends(): void
    {
        $data = $this->postJson('/api/v1/auth/guest')->assertCreated()
            ->assertJsonPath('data.user.is_guest', true)
            ->assertJsonPath('data.user.email', null)
            ->assertJsonPath('data.user.coins', 0)
            ->json('data');
        $this->assertSame('Joueur'.$data['user']['id'], $data['user']['pseudo']);

        $headers = ['Authorization' => 'Bearer '.$data['token']];
        $this->getJson('/api/v1/me', $headers)->assertOk();
        $this->getJson('/api/v1/lives', $headers)->assertOk()->assertJsonPath('data.lives', 5);
        $this->getJson('/api/friends', $headers)->assertForbidden()->assertJsonPath('errors.reason', 'guest_account');
        $this->postJson('/api/challenges', [], $headers)->assertForbidden()->assertJsonPath('errors.reason', 'guest_account');
    }

    public function test_saving_with_an_email_keeps_the_same_account_and_pays_the_gift_once(): void
    {
        $guest = $this->guest(['coins' => 40, 'xp_total' => 120]);

        $this->postJson('/api/v1/auth/guest/save', ['email' => 'Awa@Test.com', 'password' => 'koffi1', 'pseudo' => 'Awa225'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $guest->id)
            ->assertJsonPath('data.user.is_guest', false)
            ->assertJsonPath('data.user.email', 'awa@test.com')
            ->assertJsonPath('data.user.pseudo', 'Awa225')
            ->assertJsonPath('data.user.coins', 340)
            ->assertJsonPath('data.welcome_coins', 300);
        $this->assertSame(120, (int) $guest->fresh()->xp_total);

        $this->postJson('/api/v1/auth/guest/save', ['email' => 'autre@test.com', 'password' => 'koffi1'])
            ->assertStatus(409)->assertJsonPath('errors.reason', 'already_saved');
        $this->postJson('/api/v1/auth/login', ['email' => 'awa@test.com', 'password' => 'koffi1'])->assertOk();
    }

    public function test_saving_with_a_taken_email_or_a_short_password_is_refused(): void
    {
        User::factory()->create(['email' => 'pris@test.com']);
        $this->guest();

        $this->postJson('/api/v1/auth/guest/save', ['email' => 'pris@test.com', 'password' => 'koffi1'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/auth/guest/save', ['email' => 'neuf@test.com', 'password' => 'abc12'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_saving_with_google_links_the_guest_or_points_to_the_existing_account(): void
    {
        $this->fakeGoogle('google-1', 'awa@gmail.com');
        $guest = $this->guest();
        $this->postJson('/api/v1/auth/guest/save-google', ['id_token' => 'a.b.c'])
            ->assertOk()->assertJsonPath('data.user.id', $guest->id)->assertJsonPath('data.welcome_coins', 300);
        $this->assertSame('google-1', $guest->fresh()->google_id);

        // Un autre invité tente le même compte Google : pas de fusion.
        $this->guest();
        $this->postJson('/api/v1/auth/guest/save-google', ['id_token' => 'a.b.c'])
            ->assertStatus(409)->assertJsonPath('errors.reason', 'account_exists');
    }

    public function test_signup_takes_a_six_character_password_in_a_single_field(): void
    {
        $base = ['name' => 'Yao', 'username' => 'yao', 'email' => 'yao@test.com'];
        $this->postJson('/api/v1/auth/register', $base + ['password' => 'abcde'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/register', $base + ['password' => 'abcdef', 'password_confirmation' => 'autre1'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/register', $base + ['password' => '225225'])->assertCreated();
        $this->postJson('/api/auth/register', ['pseudo' => 'Ama', 'email' => 'ama@test.com', 'password' => 'abidjan'])->assertCreated();
    }

    public function test_abandoned_guests_are_deleted_after_ninety_days_but_never_saved_accounts(): void
    {
        $old = $this->guest(['created_at' => now()->subDays(120)]);
        $active = $this->guest(['created_at' => now()->subDays(120)]);
        GameSession::query()->create(['user_id' => $active->id, 'mode' => 'chrono', 'status' => 'completed', 'total_questions' => 10, 'started_at' => now()->subDays(3)]);
        $recent = $this->guest();
        $saved = User::factory()->create(['created_at' => now()->subDays(400)]);

        $this->artisan('guests:prune')->assertExitCode(0);

        $this->assertSoftDeleted('users', ['id' => $old->id]);
        foreach ([$active, $recent, $saved] as $user) {
            $this->assertNotSoftDeleted('users', ['id' => $user->id]);
        }
    }

    private function guest(array $attributes = []): User
    {
        $guest = User::factory()->create($attributes + ['email' => null, 'password' => null, 'coins' => 0]);
        $guest->forceFill(['is_guest' => true] + array_intersect_key($attributes, ['created_at' => true]))->save();
        Sanctum::actingAs($guest);

        return $guest;
    }

    private function fakeGoogle(string $sub, string $email): void
    {
        config(['services.google.client_id' => 'test-client-id']);
        $service = Mockery::mock(GoogleAuthService::class, [app(ProgressionService::class), app(RewardService::class)])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('verifyIdToken')->andReturn((object) ['sub' => $sub, 'email' => $email, 'email_verified' => true]);
        $this->app->instance(GoogleAuthService::class, $service);
    }
}
