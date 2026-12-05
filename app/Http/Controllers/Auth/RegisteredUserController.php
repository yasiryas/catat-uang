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
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function __construct(private readonly FamilyService $familyService) {}

    /**
     * Display the registration view.
     */
    public function create(Request $request): View
    {
        return view('auth.register', [
            'invitation' => $this->resolveInvitation($request),
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $context = $this->activeInvitationContext($request);

        if ($context && strcasecmp($request->string('email')->toString(), $context['email']) !== 0) {
            throw ValidationException::withMessages([
                'email' => 'Gunakan email yang diundang: '.$context['email'],
            ]);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => $request->password,
        ]);

        event(new Registered($user));

        Auth::login($user);

        if ($context) {
            $request->session()->forget('family_invitation');

            $invitation = FamilyInvitation::find($context['id']);
            $result = $invitation
                ? $this->familyService->acceptInvitation($user, $invitation, $context['token'])
                : ['ok' => false, 'message' => 'Undangan tidak ditemukan.'];

            return $result['ok']
                ? redirect()->route('family.index')->with('success', $result['message'])
                : redirect()->route('dashboard')->with('error', $result['message']);
        }

        return redirect(route('dashboard', absolute: false));
    }

    /**
     * @return array{id: int, token: string, email: string}|null
     */
    private function activeInvitationContext(Request $request): ?array
    {
        $context = $request->session()->get('family_invitation');

        if (! is_array($context) || ! isset($context['id'], $context['token'], $context['email'])) {
            return null;
        }

        $invitation = FamilyInvitation::find($context['id']);
        $error = $invitation
            ? $this->familyService->validateRegistrationInvitation($invitation, $context['token'])
            : 'Undangan tidak ditemukan.';

        if ($error !== null || strcasecmp($invitation->email, $context['email']) !== 0) {
            $request->session()->forget('family_invitation');

            return null;
        }

        return $context;
    }

    private function resolveInvitation(Request $request): ?FamilyInvitation
    {
        if (! is_string($request->input('invitation')) || ! is_string($request->input('token'))) {
            $request->session()->forget('family_invitation');

            return null;
        }

        $invitation = FamilyInvitation::find($request->integer('invitation'));
        $token = $request->string('token')->toString();
        $error = $invitation
            ? $this->familyService->validateRegistrationInvitation($invitation, $token)
            : 'Undangan tidak ditemukan.';

        if ($error !== null) {
            $request->session()->flash('error', $error);

            return null;
        }

        $request->session()->put('family_invitation', [
            'id' => $invitation->id,
            'token' => $token,
            'email' => $invitation->email,
        ]);

        return $invitation;
    }
}
