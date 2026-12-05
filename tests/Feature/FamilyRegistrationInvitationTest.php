<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FamilyRegistrationInvitationTest extends TestCase
{
    use RefreshDatabase;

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

        $this->withSession(['family_invitation' => $this->context($invitation, 'plain-token')])
            ->post(route('register'), [
                'name' => 'Anggota Baru',
                'email' => 'baru@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertRedirect(route('family.index'));

        $user = User::where('email', 'baru@example.com')->firstOrFail();
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'family_id' => $family->id,
            'family_role' => 'member',
        ]);
        $this->assertDatabaseHas('family_invitations', [
            'id' => $invitation->id,
            'decision' => 'accepted',
        ]);
        $this->assertNull(session('family_invitation'));
    }

    public function test_registration_with_different_email_is_rejected_without_consuming_invitation(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, 'baru@example.com');

        $this->withSession(['family_invitation' => $this->context($invitation, 'plain-token')])
            ->post(route('register'), [
                'name' => 'Anggota Baru',
                'email' => 'lain@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'lain@example.com']);
        $this->assertDatabaseHas('family_invitations', [
            'id' => $invitation->id,
            'decision' => null,
        ]);
    }

    public function test_plain_registration_ignores_abandoned_invitation_context(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, 'baru@example.com');

        $this->withSession(['family_invitation' => $this->context($invitation, 'plain-token')]);

        $this->get(route('register'))->assertOk();

        $this->post(route('register'), [
            'name' => 'Akun Lain',
            'email' => 'lain@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('users', ['email' => 'lain@example.com', 'family_id' => null]);
        $this->assertDatabaseHas('family_invitations', ['id' => $invitation->id, 'decision' => null]);
    }

    public function test_expired_invitation_context_does_not_block_registration(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, 'baru@example.com');
        $invitation->update(['expires_at' => now()->subMinute()]);

        $this->withSession(['family_invitation' => $this->context($invitation, 'plain-token')])
            ->post(route('register'), [
                'name' => 'Akun Lain',
                'email' => 'lain@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('users', ['email' => 'lain@example.com', 'family_id' => null]);
    }

    public function test_expired_invitation_does_not_create_registration_context(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, 'baru@example.com');
        $invitation->update(['expires_at' => now()->subMinute()]);

        $this->get(route('register', ['invitation' => $invitation->id, 'token' => 'plain-token']))
            ->assertOk()
            ->assertSee('Tautan undangan sudah kedaluwarsa.')
            ->assertSessionMissing('family_invitation')
            ->assertDontSee('readonly', false);
    }

    private function context(FamilyInvitation $invitation, string $token): array
    {
        return [
            'id' => $invitation->id,
            'token' => $token,
            'email' => $invitation->email,
        ];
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
}
