<?php

namespace Tests\Feature\Auth;

use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Contracts\User as GoogleUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Tests\TestCase;

class GoogleAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'http://localhost/google/callback',
        ]);
    }

    public function test_login_page_offers_google_sign_in(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk()->assertSee(route('google.redirect'), false);
    }

    public function test_register_page_offers_google_sign_up(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk()
            ->assertSee(route('google.redirect'), false)
            ->assertSee('Daftar dengan Google');
    }

    public function test_google_redirect_route_sends_user_to_google(): void
    {
        $driver = Mockery::mock(Provider::class);
        $driver->shouldReceive('redirect')->once()->andReturn(new RedirectResponse('https://accounts.google.com/o/oauth2/auth'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $response = $this->get(route('google.redirect'));

        $response->assertRedirect('https://accounts.google.com/o/oauth2/auth');
    }

    public function test_google_redirect_fails_gracefully_when_not_configured(): void
    {
        config(['services.google.client_secret' => null]);

        $response = $this->get(route('google.redirect'));

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['email' => __('auth.google_not_configured')]);
    }

    public function test_google_callback_creates_account_and_logs_in(): void
    {
        $this->mockGoogleUser($this->googleUser('google-1', 'baru@gmail.com', 'Pengguna Baru'));

        $response = $this->get(route('google.callback'));

        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'google_id' => 'google-1',
            'email' => 'baru@gmail.com',
            'name' => 'Pengguna Baru',
        ]);
        $this->assertNotNull(User::query()->firstOrFail()->email_verified_at);
        $this->assertNull(User::query()->firstOrFail()->password);
    }

    public function test_google_callback_logs_in_existing_google_account(): void
    {
        $user = User::factory()->create([
            'google_id' => 'google-1',
            'email' => 'lama@gmail.com',
        ]);
        $this->mockGoogleUser($this->googleUser('google-1', 'lama@gmail.com'));

        $response = $this->get(route('google.callback'));

        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::query()->count());
    }

    public function test_google_callback_rejects_email_registered_without_google_link(): void
    {
        $user = User::factory()->create(['email' => 'sudah@gmail.com']);
        $this->mockGoogleUser($this->googleUser('google-2', 'sudah@gmail.com'));

        $response = $this->get(route('google.callback'));

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['email' => __('auth.google_email_in_use')]);
        $this->assertGuest();
        $this->assertNull($user->fresh()->google_id);
    }

    public function test_google_signup_with_matching_invitation_joins_family(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, 'baru@gmail.com');
        $this->mockGoogleUser($this->googleUser('google-9', 'baru@gmail.com'));

        $this->withSession(['family_invitation' => [
            'id' => $invitation->id,
            'token' => 'plain-token',
            'email' => 'baru@gmail.com',
        ]])
            ->get(route('google.callback'))
            ->assertRedirect(route('family.index'));

        $user = User::where('email', 'baru@gmail.com')->firstOrFail();
        $this->assertSame($family->id, $user->family_id);
        $this->assertSame('accepted', $invitation->fresh()->decision);
        $this->assertNull(session('family_invitation'));
    }

    public function test_google_signup_with_different_email_does_not_join(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, 'baru@gmail.com');
        $this->mockGoogleUser($this->googleUser('google-10', 'lain@gmail.com'));

        $this->withSession(['family_invitation' => [
            'id' => $invitation->id,
            'token' => 'plain-token',
            'email' => 'baru@gmail.com',
        ]])
            ->get(route('google.callback'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error');

        $this->assertNull(User::where('email', 'lain@gmail.com')->firstOrFail()->family_id);
        $this->assertNull($invitation->fresh()->decision);
    }

    public function test_google_login_ignores_expired_invitation_context(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, 'baru@gmail.com');
        $invitation->update(['expires_at' => now()->subMinute()]);
        $this->mockGoogleUser($this->googleUser('google-11', 'lain@gmail.com'));

        $this->withSession(['family_invitation' => [
            'id' => $invitation->id,
            'token' => 'plain-token',
            'email' => 'baru@gmail.com',
        ]])
            ->get(route('google.callback'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('error');

        $this->assertNull(User::where('email', 'lain@gmail.com')->firstOrFail()->family_id);
        $this->assertNull($invitation->fresh()->decision);
    }

    public function test_google_callback_redirects_with_error_when_provider_fails(): void
    {
        $driver = Mockery::mock(Provider::class);
        $driver->shouldReceive('user')->once()->andThrow(new RuntimeException('Google unavailable'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $response = $this->get(route('google.callback'));

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['email' => __('auth.google_failed')]);
        $this->assertGuest();
    }

    private function familyWithAdmin(): array
    {
        $admin = User::factory()->create();
        $family = Family::create([
            'name' => 'Keluarga Test',
            'created_by' => $admin->id,
        ]);
        $admin->update([
            'family_id' => $family->id,
            'family_role' => 'admin',
        ]);

        return [$family, $admin];
    }

    private function invitationFor(Family $family, User $admin, string $email): FamilyInvitation
    {
        return FamilyInvitation::create([
            'family_id' => $family->id,
            'email' => $email,
            'token_hash' => hash('sha256', 'plain-token'),
            'invited_by' => $admin->id,
            'expires_at' => now()->addDay(),
        ]);
    }

    private function mockGoogleUser(GoogleUser $googleUser): void
    {
        $driver = Mockery::mock(Provider::class);
        $driver->shouldReceive('user')->once()->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }

    private function googleUser(string $id, string $email, string $name = 'Pengguna Google'): GoogleUser
    {
        $googleUser = Mockery::mock(GoogleUser::class);
        $googleUser->shouldReceive('getId')->andReturn($id);
        $googleUser->shouldReceive('getEmail')->andReturn($email);
        $googleUser->shouldReceive('getName')->andReturn($name);

        return $googleUser;
    }
}
