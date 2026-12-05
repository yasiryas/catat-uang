# Family Member Invite (Gmail-style) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admin can search registered accounts and invite any email, including unregistered ones that auto-join after registration.

**Architecture:** Reuse `family_invitations` with token-hash and signed public pages. A search endpoint feeds an Alpine typeahead; invitation context is carried through registration and Google OAuth via session.

**Tech Stack:** Laravel 12, Blade, Alpine.js, Ziggy, PHPUnit, SQLite in-memory tests.

**Spec:** `docs/superpowers/specs/2026-12-05-family-member-invite-design.md`

## Global Constraints

- Keep Indonesian copy used by the app.
- Invitation TTL is 3 days (`FamilyService::INVITATION_TTL_DAYS`).
- Invitation pages use `signed` URLs plus `token` hash validation.
- Search is admin-only and returns at most 8 results.
- No new migrations.
- Verify with `php artisan test`, `npm run build`, `php artisan view:cache`, `vendor/bin/pint --test`.

## Review Focus

- Email typed with uppercase or spaces must still invite the right address.
- Search with `<2` chars or `%`/`_` must not error or dump the whole user table.
- Tampered, expired, used, or cancelled invitation links must show a clear message, never 500.
- Registering with a different email while invitation context exists must not consume the invitation.
- Google login with a different email must not join the family and must leave the invitation pending.

---

### Task 1: Search registered candidates

**Files:**
- Modify: `app/Services/FamilyService.php`
- Modify: `app/Http/Controllers/FamilyController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/FamilyMemberSearchTest.php` (create)

**Interfaces:**
- Produces: `FamilyService::searchCandidates(User $admin, string $query): \Illuminate\Database\Eloquent\Collection<int, User>`
- Produces: `GET family/members/search?q=` → `{"results":[{"id":int,"name":string,"email":string,"status":"available"|"other_family"}]}`

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/FamilyMemberSearchTest.php` with `RefreshDatabase`. Helper `familyWithAdmin()` from `FamilyInvitationTest`. Tests:

```php
public function test_admin_searches_registered_users_by_name_and_email(): void
{
    [$family, $admin] = $this->familyWithAdmin();
    $match = User::factory()->create(['name' => 'Budi Santoso', 'email' => 'budi@example.com']);
    User::factory()->create(['name' => 'Siti', 'email' => 'siti@example.com']);

    $this->actingAs($admin)
        ->getJson(route('family.members.search', ['q' => 'budi']))
        ->assertOk()
        ->assertJsonPath('results.0.email', $match->email)
        ->assertJsonCount(1, 'results');

    $this->actingAs($admin)
        ->getJson(route('family.members.search', ['q' => 'siti@']))
        ->assertOk()
        ->assertJsonPath('results.0.email', 'siti@example.com');
}

public function test_search_excludes_current_family_and_marks_other_family(): void
{
    [$family, $admin] = $this->familyWithAdmin();
    User::factory()->create(['name' => 'Anggota Sendiri', 'family_id' => $family->id, 'family_role' => 'member']);
    $other = User::factory()->create(['name' => 'Anggota Lain']);
    Family::create(['name' => 'Keluarga Lain', 'created_by' => $other->id]);
    $other->update(['family_id' => 2, 'family_role' => 'admin']);

    $response = $this->actingAs($admin)->getJson(route('family.members.search', ['q' => 'Anggota']));

    $response->assertOk()->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.status', 'other_family');
}
```

Additional cases: non-admin returns 403; query `'a'` and `'%'` return empty `results`; result list never contains `password` or `family_id` keys.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=FamilyMemberSearchTest`
Expected: FAIL, route `family.members.search` not defined.

- [ ] **Step 3: Implement service, controller, route**

In `FamilyService`:

```php
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

public function searchCandidates(User $admin, string $query): Collection
{
    $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($query)).'%';

    return User::query()
        ->whereKeyNot($admin->id)
        ->where(fn (Builder $q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term))
        ->where(fn (Builder $q) => $q->whereNull('family_id')->orWhere('family_id', '!=', $admin->family_id))
        ->orderBy('name')
        ->limit(8)
        ->get(['id', 'name', 'email', 'family_id']);
}
```

In `FamilyController`:

```php
public function search(Request $request)
{
    abort_unless($request->user()->isFamilyAdmin(), 403);

    $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
    $query = trim((string) ($validated['q'] ?? ''));

    if (mb_strlen($query) < 2) {
        return response()->json(['results' => []]);
    }

    $results = $this->familyService->searchCandidates($request->user(), $query)
        ->map(fn (User $candidate) => [
            'id' => $candidate->id,
            'name' => $candidate->name,
            'email' => $candidate->email,
            'status' => $candidate->family_id === null ? 'available' : 'other_family',
        ]);

    return response()->json(['results' => $results]);
}
```

In `routes/web.php` inside the `auth` group, next to other family routes:

```php
Route::get('family/members/search', [FamilyController::class, 'search'])
    ->middleware('throttle:30,1')
    ->name('family.members.search');
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter=FamilyMemberSearchTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/FamilyService.php app/Http/Controllers/FamilyController.php routes/web.php tests/Feature/FamilyMemberSearchTest.php
git commit -m "feat: search registered users for family invite"
```

### Task 2: Invite unregistered email

**Files:**
- Modify: `app/Services/FamilyService.php`
- Modify: `app/Notifications/FamilyInvitation.php`
- Modify: `app/Http/Requests/InviteFamilyMemberRequest.php`
- Test: `tests/Feature/FamilyInvitationTest.php`

**Interfaces:**
- Produces: `inviteMember()` result adds `'status' => 'invited'|'needs_registration'`.
- Produces: `FamilyInvitationNotification::__construct(FamilyInvitation $invitation, string $token, bool $requiresRegistration = false)`.

- [ ] **Step 1: Write the failing tests**

Add to `FamilyInvitationTest`:

```php
public function test_admin_can_invite_unregistered_email(): void
{
    [, $admin] = $this->familyWithAdmin();
    Notification::fake();

    $this->actingAs($admin)
        ->postJson(route('family.invite'), ['email' => 'baru@example.com'])
        ->assertOk()
        ->assertJsonPath('status', 'needs_registration');

    $this->assertDatabaseHas('family_invitations', [
        'email' => 'baru@example.com',
        'decision' => null,
    ]);
    Notification::assertSentOnDemand(
        FamilyInvitationNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'baru@example.com',
    );
}

public function test_invite_email_is_lowercased_and_trimmed(): void
{
    [, $admin] = $this->familyWithAdmin();
    Notification::fake();

    $this->actingAs($admin)
        ->postJson(route('family.invite'), ['email' => '  Baru@Example.COM '])
        ->assertOk();

    $this->assertDatabaseHas('family_invitations', ['email' => 'baru@example.com']);
}
```

Existing test `test_admin_can_send_invitation_without_changing_membership_or_data` must still pass and now assert `status` is `invited`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=FamilyInvitationTest`
Expected: FAIL, unregistered email returns 422 "Tidak ada akun...".

- [ ] **Step 3: Implement request normalization, service, notification**

`InviteFamilyMemberRequest`:

```php
protected function prepareForValidation(): void
{
    $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
}
```

Keep rules `['required','string','email','max:255']` (drop `lowercase`).

`FamilyService::inviteMember()`: remove the "Tidak ada akun" early return; branch send:

```php
if ($invitee) {
    $invitee->notify(new FamilyInvitationNotification($invitation, $token));
    $message = "Undangan dikirim ke {$invitee->name}.";
} else {
    Notification::route('mail', $email)->notify(new FamilyInvitationNotification($invitation, $token, true));
    $message = "Undangan dikirim ke {$email}.";
}

return [
    'ok' => true,
    'message' => $message,
    'status' => $invitee ? 'invited' : 'needs_registration',
    'invitation' => $invitation,
];
```

Import `Illuminate\Support\Facades\Notification`.

`FamilyInvitationNotification`: add third constructor property and branch in `toMail()`:

```php
$name = $notifiable instanceof \App\Models\User ? $notifiable->name : null;
$message = (new MailMessage)->subject('Undangan Bergabung Keluarga - '.config('app.name'));
$message = $name ? $message->greeting('Halo '.$name.'!') : $message->greeting('Halo!');

if ($this->requiresRegistration) {
    return $message
        ->line('Anda diundang bergabung dengan '.$this->invitation->family->name.'.')
        ->line('Email ini belum memiliki akun. Klik tombol di bawah untuk mendaftar dengan email ini; Anda otomatis bergabung ke keluarga.')
        ->action('Daftar & Bergabung', $url)
        ->line('Tautan ini berlaku hingga '.$this->invitation->expires_at->translatedFormat('d F Y H:i').'.')
        ->line('Jika Anda tidak merasa diundang, abaikan email ini.');
}
```

Keep the registered branch copy as-is.

`FamilyController::invite()` returns `['message' => ..., 'status' => ...]` for JSON responses; keep flash path.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter=FamilyInvitationTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/FamilyService.php app/Notifications/FamilyInvitation.php app/Http/Requests/InviteFamilyMemberRequest.php app/Http/Controllers/FamilyController.php tests/Feature/FamilyInvitationTest.php
git commit -m "feat: invite unregistered emails to a family"
```

### Task 3: Public invitation page

**Files:**
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/FamilyController.php`
- Modify: `app/Services/FamilyService.php`
- Modify: `resources/views/family/invitation.blade.php`
- Test: `tests/Feature/FamilyInvitationTest.php`

**Interfaces:**
- Produces: `FamilyService::validateInvitationLink(FamilyInvitation $invitation, string $token): ?string` (null = valid).
- Produces: guest-view variables `isGuest`, `hasAccount`, `registerUrl`, `loginUrl` for `family.invitation`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_guest_can_open_signed_invitation_page(): void
{
    [, $admin] = $this->familyWithAdmin();
    $invitation = $this->invitationFor($admin->family, $admin, User::factory()->make(['email' => 'baru@example.com']));

    $this->get($this->signedUrl('family.invitations.show', $invitation))
        ->assertOk()
        ->assertSee($admin->family->name)
        ->assertSee('Daftar untuk bergabung')
        ->assertSee(route('register', ['invitation' => $invitation->id, 'token' => 'plain-token']), false);
}

public function test_guest_page_shows_login_when_account_exists(): void
{
    [, $admin] = $this->familyWithAdmin();
    $invitee = User::factory()->create();
    $invitation = $this->invitationFor($admin->family, $admin, $invitee);

    $this->get($this->signedUrl('family.invitations.show', $invitation))
        ->assertOk()
        ->assertSee('Masuk untuk menerima');
}

public function test_tampered_or_used_invitation_link_is_rejected(): void
{
    [, $admin] = $this->familyWithAdmin();
    $invitation = $this->invitationFor($admin->family, $admin, User::factory()->create());

    $this->get($this->signedUrl('family.invitations.show', $invitation).'&token=wrong')
        ->assertRedirect(route('login'));

    $invitation->update(['decision' => 'rejected']);

    $this->get($this->signedUrl('family.invitations.show', $invitation))
        ->assertRedirect(route('login'));
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=FamilyInvitationTest`
Expected: FAIL, guest gets redirect to login for a public link.

- [ ] **Step 3: Implement public route, guest branch, view**

Move only the show route outside the `auth` group:

```php
Route::get('family/invitations/{invitation}', [FamilyController::class, 'showInvitation'])
    ->middleware('signed')
    ->name('family.invitations.show');
```

Leave accept/reject inside the auth + signed group.

`FamilyService`: extract the link checks into public `validateInvitationLink()` and have `validateInvitation()` call it before the email/membership checks.

`FamilyController::showInvitation()`:

```php
$error = $this->familyService->validateInvitationLink($invitation, $token);

if ($error !== null) {
    return $request->user()
        ? redirect()->route('family.index')->with('error', $error)
        : redirect()->route('login')->withErrors(['email' => $error]);
}

if ($request->user()) {
    $result = $this->familyService->viewInvitation($request->user(), $invitation, $token);
    if (! $result['ok']) {
        return redirect()->route('family.index')->with('error', $result['message']);
    }

    return view('family.invitation', [/* existing acceptUrl, rejectUrl */ 'isGuest' => false]);
}

$request->session()->put('url.intended', $request->fullUrl());

return view('family.invitation', [
    'family' => $invitation->family,
    'invitation' => $invitation,
    'isGuest' => true,
    'hasAccount' => User::where('email', $invitation->email)->exists(),
    'registerUrl' => route('register', ['invitation' => $invitation->id, 'token' => $token]),
    'loginUrl' => route('login'),
]);
```

`invitation.blade.php`: use `@extends(auth()->check() ? 'layouts.app' : 'layouts.guest')`; when `$isGuest`, render the family/email/expiry details plus either `Masuk untuk menerima` (loginUrl) or `Daftar untuk bergabung` (registerUrl). Logged-in branch keeps the current accept/reject forms.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter=FamilyInvitationTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add routes/web.php app/Http/Controllers/FamilyController.php app/Services/FamilyService.php resources/views/family/invitation.blade.php tests/Feature/FamilyInvitationTest.php
git commit -m "feat: public family invitation page"
```

### Task 4: Register and join from invitation

**Files:**
- Modify: `app/Services/FamilyService.php`
- Modify: `app/Http/Controllers/Auth/RegisteredUserController.php`
- Modify: `resources/views/auth/register.blade.php`
- Test: `tests/Feature/FamilyRegistrationInvitationTest.php` (create)

**Interfaces:**
- Produces: `FamilyService::validateRegistrationInvitation(FamilyInvitation $invitation, string $token): ?string`.
- Session key `family_invitation` holds `['id' => int, 'token' => string, 'email' => string]`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_invited_email_is_prefilled_and_readonly(): void
{
    [$family, $admin] = $this->familyWithAdmin();
    $invitation = $this->invitationFor($family, $admin, 'baru@example.com');

    $this->get(route('register', ['invitation' => $invitation->id, 'token' => 'plain-token']))
        ->assertOk()
        ->assertSee('value="baru@example.com"', false)
        ->assertSee('readonly', false)
        ->assertSee($family->name);
}

public function test_registration_joins_family_and_consumes_invitation(): void
{
    [$family, $admin] = $this->familyWithAdmin();
    $invitation = $this->invitationFor($family, $admin, 'baru@example.com');

    $this->withSession(['family_invitation' => ['id' => $invitation->id, 'token' => 'plain-token', 'email' => 'baru@example.com']])
        ->post(route('register'), [
            'name' => 'Anggota Baru',
            'email' => 'baru@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
        ->assertRedirect(route('family.index'));

    $user = User::where('email', 'baru@example.com')->firstOrFail();
    $this->assertDatabaseHas('users', ['id' => $user->id, 'family_id' => $family->id, 'family_role' => 'member']);
    $this->assertDatabaseHas('family_invitations', ['id' => $invitation->id, 'decision' => 'accepted']);
    $this->assertNull(session('family_invitation'));
}
```

Also: registering with a different email while context exists returns an `email` validation error and does not consume the invitation; an expired or used token on `GET register` shows an error and does not create a session context.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=FamilyRegistrationInvitationTest`
Expected: FAIL, email not prefilled and user not joined.

- [ ] **Step 3: Implement context and auto-join**

`FamilyService`:

```php
public function validateRegistrationInvitation(FamilyInvitation $invitation, string $token): ?string
{
    if ($error = $this->validateInvitationLink($invitation, $token)) {
        return $error;
    }

    if (User::where('email', $invitation->email)->exists()) {
        return 'Email undangan ini sudah terdaftar. Silakan masuk untuk menerima undangan.';
    }

    return null;
}
```

`RegisteredUserController`: inject `FamilyService` in the constructor. `create(Request $request)` reads `invitation` + `token`; when valid, store the session context and pass `$invitation` to the view; when invalid, flash `error`. `store(Request $request)` reads context **before** creating the user; rejects a mismatched email with `ValidationException::withMessages(['email' => 'Gunakan email yang diundang: '.$context['email']])`; after `Auth::login`, calls `acceptInvitation` and redirects to `family.index` (success) or `dashboard` (error), then forgets the session key. Without context, keep the current dashboard redirect.

`register.blade.php`: show a banner with the family name; when `$invitation` exists, render the email input with `value="{{ old('email', $invitation->email) }}" readonly`.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter=FamilyRegistrationInvitationTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/FamilyService.php app/Http/Controllers/Auth/RegisteredUserController.php resources/views/auth/register.blade.php tests/Feature/FamilyRegistrationInvitationTest.php
git commit -m "feat: join family when registering from an invitation"
```

### Task 5: Google login joins the invited family

**Files:**
- Modify: `app/Http/Controllers/Auth/GoogleAuthController.php`
- Test: `tests/Feature/Auth/GoogleAuthenticationTest.php`

**Interfaces:**
- Consumes: session key `family_invitation` and `FamilyService::acceptInvitation(User $invitee, FamilyInvitation $invitation, string $token): array{ok:bool,message:string}`.

- [ ] **Step 1: Write the failing tests**

Add to `GoogleAuthenticationTest`, using the existing `mockGoogleUser()` helper:

```php
public function test_google_signup_with_matching_invitation_joins_family(): void
{
    [$family, $admin] = $this->familyWithAdmin();
    $invitation = $this->invitationFor($family, $admin, 'baru@gmail.com');
    $this->mockGoogleUser($this->googleUser('google-9', 'baru@gmail.com'));

    $this->withSession(['family_invitation' => ['id' => $invitation->id, 'token' => 'plain-token', 'email' => 'baru@gmail.com']])
        ->get(route('google.callback'))
        ->assertRedirect(route('family.index'));

    $user = User::where('email', 'baru@gmail.com')->firstOrFail();
    $this->assertSame($family->id, $user->family_id);
    $this->assertSame('accepted', $invitation->fresh()->decision);
}

public function test_google_signup_with_different_email_does_not_join(): void
{
    [$family, $admin] = $this->familyWithAdmin();
    $invitation = $this->invitationFor($family, $admin, 'baru@gmail.com');
    $this->mockGoogleUser($this->googleUser('google-10', 'lain@gmail.com'));

    $this->withSession(['family_invitation' => ['id' => $invitation->id, 'token' => 'plain-token', 'email' => 'baru@gmail.com']])
        ->get(route('google.callback'))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('error');

    $this->assertNull(User::where('email', 'lain@gmail.com')->firstOrFail()->family_id);
    $this->assertNull($invitation->fresh()->decision);
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=GoogleAuthenticationTest`
Expected: FAIL, Google user lands on dashboard without joining.

- [ ] **Step 3: Implement callback join**

Change `callback()` to accept `Request $request`. After `Auth::login($user)`, pull the context:

```php
$context = $request->session()->pull('family_invitation');

if ($context) {
    $invitation = FamilyInvitation::find($context['id']);

    if ($invitation && strcasecmp($user->email, $invitation->email) === 0) {
        $result = $this->familyService->acceptInvitation($user, $invitation, $context['token']);

        return $result['ok']
            ? redirect()->route('family.index')->with('success', $result['message'])
            : redirect()->route('dashboard')->with('error', $result['message']);
    }

    return redirect()->route('dashboard')->with('error', 'Email Google tidak cocok dengan undangan.');
}

return redirect()->intended(route('dashboard', absolute: false));
```

Inject `FamilyService` via the constructor.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter=GoogleAuthenticationTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Auth/GoogleAuthController.php tests/Feature/Auth/GoogleAuthenticationTest.php
git commit -m "feat: join family on Google signup from invitation"
```

### Task 6: Typeahead UI and pending invitations

**Files:**
- Modify: `app/Http/Controllers/FamilyController.php`
- Modify: `app/Services/FamilyService.php`
- Modify: `routes/web.php`
- Modify: `resources/views/family/index.blade.php`
- Modify: `resources/js/app.js`
- Test: `tests/Feature/FamilyInvitationTest.php`, `tests/Feature/AlpineEscapingTest.php`

**Interfaces:**
- Produces: `FamilyService::cancelInvitation(User $admin, FamilyInvitation $invitation): array{ok:bool,message:string}`.
- Produces: `DELETE family/invitations/{invitation}` → name `family.invitations.destroy`.
- Produces: `$pendingInvitations` collection in `family.index`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_admin_sees_and_cancels_pending_invitation(): void
{
    [$family, $admin] = $this->familyWithAdmin();
    $invitation = $this->invitationFor($family, $admin, 'baru@example.com');

    $this->actingAs($admin)->get(route('family.index'))
        ->assertOk()->assertSee('baru@example.com')->assertSee('Batalkan');

    $this->actingAs($admin)->deleteJson(route('family.invitations.destroy', $invitation))
        ->assertOk();

    $this->assertDatabaseMissing('family_invitations', ['id' => $invitation->id]);
}

public function test_admin_cannot_cancel_another_familys_invitation(): void
{
    [, $admin] = $this->familyWithAdmin();
    $otherAdmin = User::factory()->create();
    $otherFamily = Family::create(['name' => 'Lain', 'created_by' => $otherAdmin->id]);
    $otherAdmin->update(['family_id' => $otherFamily->id, 'family_role' => 'admin']);
    $invitation = $this->invitationFor($otherFamily, $otherAdmin, 'lain@example.com');

    $this->actingAs($admin)->deleteJson(route('family.invitations.destroy', $invitation))
        ->assertStatus(422);

    $this->assertDatabaseHas('family_invitations', ['id' => $invitation->id]);
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=FamilyInvitationTest`
Expected: FAIL, route `family.invitations.destroy` not defined.

- [ ] **Step 3: Implement controller, service, route, view, JS**

`FamilyController::index()` passes pending invitations:

```php
$user = auth()->user();
$pendingInvitations = $user->family_id
    ? FamilyInvitation::where('family_id', $user->family_id)->pending()->where('expires_at', '>', now())->orderBy('expires_at')->get()
    : collect();

return view('family.index', compact('pendingInvitations'));
```

`FamilyService::cancelInvitation()`: reject non-admin, reject invitations from another family, reject already-used ones, then delete and return `['ok' => true, 'message' => 'Undangan dibatalkan.']`.

Route inside the auth group (not signed): `Route::delete('family/invitations/{invitation}', [FamilyController::class, 'destroyInvitation'])->name('family.invitations.destroy');`

`FamilyController::destroyInvitation()` returns JSON 200/422 for AJAX, redirect otherwise.

`family/index.blade.php`: replace the email form with the typeahead described below, add the pending list under it, and pass data with `@js(...)` only (never raw string interpolation).

`resources/js/app.js` `familyPage()`: add `invite` state and methods `searchMembers()`, `selectCandidate()`, `inviteEmail()`, `sendInvite()`, `cancelInvitation()`. `searchMembers()` debounces 250 ms, skips queries under 2 chars, and ignores failed requests. `sendInvite()` posts JSON to `route('family.invite')` with the CSRF meta token and shows `data.message` in `$toast` before reloading. `cancelInvitation()` confirms with `Swal.fire` then sends DELETE to `route('family.invitations.destroy', invitation.id)`.

Typeahead copy:
- Input placeholder: `Cari nama atau email...`
- Result row: initial avatar, name, email, `Sudah di keluarga lain` badge for `other_family` (disabled).
- Email-mode row: `Undang {email} via email`.
- Selected chip: name/email with remove button.
- Submit button: `Kirim Undangan`.
- Pending card title: `Undangan Menunggu`, with email, expiry, and `Batalkan`.

- [ ] **Step 4: Run tests and build**

Run: `php artisan test --filter='FamilyInvitationTest|AlpineEscapingTest'`
Expected: PASS.
Run: `npm run build`
Expected: build succeeds.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/FamilyController.php app/Services/FamilyService.php routes/web.php resources/views/family/index.blade.php resources/js/app.js tests/Feature/FamilyInvitationTest.php tests/Feature/AlpineEscapingTest.php
git commit -m "feat: Gmail-style family member invite UI"
```

### Task 7: Full verification

**Files:** none.

- [ ] **Step 1: Run the whole suite**

Run: `php artisan test`
Expected: all tests pass.

- [ ] **Step 2: Build and cache views**

Run: `npm run build`
Expected: success.
Run: `php artisan view:cache`
Expected: Blade templates compiled without errors.

- [ ] **Step 3: Check style**

Run: `vendor/bin/pint --test`
Expected: no changes required.

- [ ] **Step 4: Report**

Summarize changed flows, test counts, and any production follow-up (SMTP check, deploy).
