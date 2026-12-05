<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use App\Notifications\FamilyInvitation as FamilyInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class FamilyInvitationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_send_invitation_without_changing_membership_or_data(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitee = User::factory()->create();
        $account = Account::create([
            'user_id' => $invitee->id,
            'name' => 'Dompet Pribadi',
            'type' => 'cash',
        ]);

        Notification::fake();

        $this->actingAs($admin)
            ->postJson(route('family.invite'), ['email' => $invitee->email])
            ->assertOk()
            ->assertJsonPath('status', 'invited');

        $this->assertDatabaseHas('family_invitations', [
            'family_id' => $family->id,
            'email' => $invitee->email,
            'invited_by' => $admin->id,
            'decision' => null,
        ]);
        $this->assertDatabaseHas('users', ['id' => $invitee->id, 'family_id' => null]);
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'family_id' => null]);
        Notification::assertSentTo($invitee, FamilyInvitationNotification::class);
    }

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

    public function test_non_admin_cannot_invite(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $member = User::factory()->create([
            'family_id' => $admin->family_id,
            'family_role' => 'member',
        ]);

        $this->actingAs($member)
            ->post(route('family.invite'), ['email' => User::factory()->create()->email])
            ->assertSessionHas('error');

        $this->assertDatabaseCount('family_invitations', 0);
    }

    public function test_admin_sees_and_cancels_pending_invitation(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, new User(['email' => 'baru@example.com']));

        $this->actingAs($admin)->get(route('family.index'))
            ->assertOk()
            ->assertSee('baru@example.com')
            ->assertSee('Batalkan');

        $this->actingAs($admin)
            ->deleteJson(route('family.invitations.destroy', $invitation))
            ->assertOk();

        $this->assertDatabaseHas('family_invitations', [
            'id' => $invitation->id,
            'decision' => 'cancelled',
        ]);
    }

    public function test_admin_can_reinvite_email_after_previous_invitation_expired(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $expired = $this->invitationFor($family, $admin, new User(['email' => 'baru@example.com']));
        $expired->update(['expires_at' => now()->subMinute()]);

        Notification::fake();

        $this->actingAs($admin)
            ->postJson(route('family.invite'), ['email' => 'baru@example.com'])
            ->assertOk()
            ->assertJsonPath('status', 'needs_registration');

        $this->assertSame(2, FamilyInvitation::where('email', 'baru@example.com')->count());
    }

    public function test_cancelled_invitation_link_shows_clear_message(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, new User(['email' => 'baru@example.com']));
        $url = $this->signedUrl('family.invitations.show', $invitation);

        $this->actingAs($admin)
            ->deleteJson(route('family.invitations.destroy', $invitation))
            ->assertOk();

        Auth::logout();

        $this->get($url)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Undangan ini sudah dibatalkan.']);
    }

    public function test_expired_notification_link_shows_clear_message(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($family, $admin, new User(['email' => 'baru@example.com']));
        $invitation->update(['expires_at' => now()->subMinute()]);

        $notification = new FamilyInvitationNotification($invitation->fresh(), 'plain-token', true);
        $url = $notification->toMail(new User(['name' => 'Baru']))->actionUrl;

        $this->get($url)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Tautan undangan sudah kedaluwarsa.']);
    }

    public function test_admin_cannot_cancel_another_familys_invitation(): void
    {
        [, $admin] = $this->familyWithAdmin();

        $otherAdmin = User::factory()->create();
        $otherFamily = Family::create(['name' => 'Keluarga Lain', 'created_by' => $otherAdmin->id]);
        $otherAdmin->update(['family_id' => $otherFamily->id, 'family_role' => 'admin']);
        $invitation = $this->invitationFor($otherFamily, $otherAdmin, new User(['email' => 'lain@example.com']));

        $this->actingAs($admin)
            ->deleteJson(route('family.invitations.destroy', $invitation))
            ->assertStatus(422);

        $this->assertDatabaseHas('family_invitations', ['id' => $invitation->id]);
    }

    public function test_guest_can_open_signed_invitation_page(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($admin->family, $admin, new User(['email' => 'baru@example.com']));

        $this->get($this->signedUrl('family.invitations.show', $invitation))
            ->assertOk()
            ->assertSee($admin->family->name)
            ->assertSee('Daftar untuk bergabung')
            ->assertSee(e(route('register', ['invitation' => $invitation->id, 'token' => 'plain-token'])), false);
    }

    public function test_guest_page_shows_login_when_account_exists(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $invitee = User::factory()->create();
        $invitation = $this->invitationFor($admin->family, $admin, $invitee);

        $this->get($this->signedUrl('family.invitations.show', $invitation))
            ->assertOk()
            ->assertSee('Masuk untuk menerima')
            ->assertDontSee('Daftar untuk bergabung');
    }

    public function test_tampered_or_used_invitation_link_is_rejected(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $invitation = $this->invitationFor($admin->family, $admin, new User(['email' => 'baru@example.com']));

        $this->get($this->signedUrl('family.invitations.show', $invitation).'&token=wrong')
            ->assertForbidden();

        $invitation->update(['decision' => 'rejected']);

        $this->get($this->signedUrl('family.invitations.show', $invitation))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Undangan ini sudah digunakan.']);
    }

    public function test_invitation_page_requires_valid_signature(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $invitee = User::factory()->create();
        $invitation = $this->invitationFor($admin->family, $admin, $invitee);
        $url = $this->signedUrl('family.invitations.show', $invitation);

        $this->actingAs($invitee)->get($url)->assertOk();
        $this->actingAs($invitee)->get($url.'&token=wrong')->assertForbidden();
    }

    public function test_user_with_different_email_cannot_accept(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $invitee = User::factory()->create();
        $other = User::factory()->create();
        $invitation = $this->invitationFor($admin->family, $admin, $invitee);

        $this->actingAs($other)
            ->post($this->signedUrl('family.invitations.accept', $invitation))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $other->id, 'family_id' => null]);
        $this->assertDatabaseHas('family_invitations', ['id' => $invitation->id, 'decision' => null]);
    }

    public function test_invitee_can_accept_without_data_relocation(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $invitee = User::factory()->create();
        $account = Account::create([
            'user_id' => $invitee->id,
            'name' => 'Dompet Pribadi',
            'type' => 'cash',
        ]);
        $invitation = $this->invitationFor($family, $admin, $invitee);

        $this->actingAs($invitee)
            ->post($this->signedUrl('family.invitations.accept', $invitation))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', [
            'id' => $invitee->id,
            'family_id' => $family->id,
            'family_role' => 'member',
        ]);
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'family_id' => null]);
        $this->assertDatabaseHas('family_invitations', [
            'id' => $invitation->id,
            'decision' => 'accepted',
        ]);
        $this->assertNotNull($invitation->fresh()->used_at);
    }

    public function test_accepted_invitation_cannot_be_used_again(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $invitee = User::factory()->create();
        $invitation = $this->invitationFor($admin->family, $admin, $invitee);
        $url = $this->signedUrl('family.invitations.accept', $invitation);

        $this->actingAs($invitee)->post($url)->assertSessionHas('success');
        $this->actingAs($invitee)->post($url)->assertSessionHas('error');
    }

    public function test_invitee_can_reject_invitation(): void
    {
        [, $admin] = $this->familyWithAdmin();
        $invitee = User::factory()->create();
        $invitation = $this->invitationFor($admin->family, $admin, $invitee);

        $this->actingAs($invitee)
            ->post($this->signedUrl('family.invitations.reject', $invitation))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['id' => $invitee->id, 'family_id' => null]);
        $this->assertDatabaseHas('family_invitations', [
            'id' => $invitation->id,
            'decision' => 'rejected',
        ]);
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

    private function invitationFor(Family $family, User $admin, User $invitee): FamilyInvitation
    {
        return FamilyInvitation::create([
            'family_id' => $family->id,
            'email' => $invitee->email,
            'token_hash' => hash('sha256', 'plain-token'),
            'invited_by' => $admin->id,
            'expires_at' => now()->addDay(),
        ]);
    }

    private function signedUrl(string $route, FamilyInvitation $invitation): string
    {
        return URL::temporarySignedRoute($route, $invitation->expires_at->copy()->addDays(FamilyInvitation::SIGNATURE_GRACE_DAYS), [
            'invitation' => $invitation,
            'token' => 'plain-token',
        ]);
    }
}
