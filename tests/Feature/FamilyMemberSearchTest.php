<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FamilyMemberSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_searches_registered_users_by_name_and_email(): void
    {
        [, $admin] = $this->familyWithAdmin();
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
        User::factory()->create([
            'name' => 'Anggota Sendiri',
            'family_id' => $family->id,
            'family_role' => 'member',
        ]);

        $otherAdmin = User::factory()->create(['name' => 'Anggota Lain']);
        $otherFamily = Family::create(['name' => 'Keluarga Lain', 'created_by' => $otherAdmin->id]);
        $otherAdmin->update(['family_id' => $otherFamily->id, 'family_role' => 'admin']);

        $this->actingAs($admin)
            ->getJson(route('family.members.search', ['q' => 'Anggota']))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.status', 'other_family')
            ->assertJsonPath('results.0.email', $otherAdmin->email);
    }

    public function test_non_admin_cannot_search(): void
    {
        [$family, $admin] = $this->familyWithAdmin();
        $member = User::factory()->create([
            'family_id' => $family->id,
            'family_role' => 'member',
        ]);

        $this->actingAs($member)
            ->getJson(route('family.members.search', ['q' => 'budi']))
            ->assertForbidden();

        $this->actingAs($admin)->getJson(route('family.members.search', ['q' => 'budi']))->assertOk();
    }

    public function test_short_or_wildcard_query_returns_no_results(): void
    {
        [, $admin] = $this->familyWithAdmin();
        User::factory()->create(['name' => 'Budi', 'email' => 'budi@example.com']);

        foreach (['a', '%', '_', '  '] as $query) {
            $this->actingAs($admin)
                ->getJson(route('family.members.search', ['q' => $query]))
                ->assertOk()
                ->assertJsonPath('results', []);
        }
    }

    public function test_results_only_expose_safe_fields(): void
    {
        [, $admin] = $this->familyWithAdmin();
        User::factory()->create(['name' => 'Budi', 'email' => 'budi@example.com']);

        $result = $this->actingAs($admin)
            ->getJson(route('family.members.search', ['q' => 'budi']))
            ->assertOk()
            ->json('results.0');

        $this->assertSame(['id', 'name', 'email', 'status'], array_keys($result));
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
}
