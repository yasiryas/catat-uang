<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\FamilyInvitation;
use App\Models\User;
use App\Services\FamilyService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Contracts\User as GoogleUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

class GoogleAuthController extends Controller
{
    public function __construct(private readonly FamilyService $familyService) {}

    public function redirect(): SymfonyRedirectResponse|RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->loginFailed(__('auth.google_not_configured'));
        }

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->loginFailed(__('auth.google_not_configured'));
        }

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (Throwable) {
            return $this->loginFailed(__('auth.google_failed'));
        }

        $user = User::query()->where('google_id', $googleUser->getId())->first();

        if ($user === null && User::query()->where('email', $googleUser->getEmail())->exists()) {
            return $this->loginFailed(__('auth.google_email_in_use'));
        }

        $user ??= $this->createUser($googleUser);

        Auth::login($user);

        return $this->joinInvitedFamily($request, $user)
            ?? redirect()->intended(route('dashboard', absolute: false));
    }

    private function joinInvitedFamily(Request $request, User $user): ?RedirectResponse
    {
        $context = $request->session()->pull('family_invitation');

        if (! $context) {
            return null;
        }

        $invitation = FamilyInvitation::find($context['id']);

        if (! $invitation || $this->familyService->validateInvitationLink($invitation, $context['token']) !== null) {
            return null;
        }

        if (strcasecmp($user->email, $invitation->email) !== 0) {
            return redirect()->route('dashboard')->with('error', 'Email Google tidak cocok dengan undangan.');
        }

        $result = $this->familyService->acceptInvitation($user, $invitation, $context['token']);

        return $result['ok']
            ? redirect()->route('family.index')->with('success', $result['message'])
            : redirect()->route('dashboard')->with('error', $result['message']);
    }

    private function createUser(GoogleUser $googleUser): User
    {
        $user = User::query()->create([
            'name' => $googleUser->getName() ?: 'Pengguna Google',
            'email' => $googleUser->getEmail(),
            'google_id' => $googleUser->getId(),
            'password' => null,
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();
        event(new Registered($user));

        return $user;
    }

    private function isConfigured(): bool
    {
        return filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'))
            && filled(config('services.google.redirect'));
    }

    private function loginFailed(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
