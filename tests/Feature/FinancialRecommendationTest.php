<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Goal;
use App\Models\Period;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialRecommendationTest extends TestCase
{
    use RefreshDatabase;

    public function test_recommendation_requires_authentication(): void
    {
        $this->post(route('goals.recommend'))->assertRedirect('/login');
    }

    public function test_recommendation_is_generated_locally_from_transactions(): void
    {
        Http::preventStrayRequests();

        [$user, $period] = $this->userWithPeriod();

        $incomeCategory = Category::create(['name' => 'Gaji', 'type' => 'income']);
        $foodCategory = Category::create(['name' => 'Makan', 'type' => 'expense']);
        $transportCategory = Category::create(['name' => 'Transport', 'type' => 'expense']);

        $this->transaction($user, $period, $incomeCategory, 'income', 5_000_000);
        $this->transaction($user, $period, $foodCategory, 'expense', 1_500_000);
        $this->transaction($user, $period, $transportCategory, 'expense', 500_000);

        $response = $this->actingAs($user)->postJson(route('goals.recommend'));

        $response->assertOk()->assertJsonStructure(['content']);

        $content = $response->json('content');

        $this->assertStringContainsString('Menghemat Pengeluaran', $content);
        $this->assertStringContainsString('Makan', $content);
        $this->assertStringContainsString('60%', $content);
        $this->assertStringNotContainsString('openrouter', strtolower($content));
    }

    public function test_recommendation_flags_a_budget_deficit(): void
    {
        [$user, $period] = $this->userWithPeriod();

        $incomeCategory = Category::create(['name' => 'Gaji', 'type' => 'income']);
        $expenseCategory = Category::create(['name' => 'Belanja', 'type' => 'expense']);

        $this->transaction($user, $period, $incomeCategory, 'income', 1_000_000);
        $this->transaction($user, $period, $expenseCategory, 'expense', 1_500_000);

        $response = $this->actingAs($user)->postJson(route('goals.recommend'));

        $response->assertOk();

        $content = $response->json('content');

        $this->assertStringContainsString('Defisit', $content);
        $this->assertStringContainsString('menyeimbangkan anggaran', $content);
    }

    public function test_recommendation_includes_goal_progress_and_timeline(): void
    {
        [$user, $period] = $this->userWithPeriod();

        $incomeCategory = Category::create(['name' => 'Gaji', 'type' => 'income']);
        $expenseCategory = Category::create(['name' => 'Makan', 'type' => 'expense']);

        $this->transaction($user, $period, $incomeCategory, 'income', 5_000_000);
        $this->transaction($user, $period, $expenseCategory, 'expense', 2_000_000);

        Goal::create([
            'user_id' => $user->id,
            'name' => 'Dana Darurat',
            'type' => 'savings',
            'target_amount' => 10_000_000,
            'period_id' => $period->id,
            'end_date' => now()->addDays(60)->toDateString(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->postJson(route('goals.recommend'));

        $response->assertOk();

        $content = $response->json('content');

        $this->assertStringContainsString('Dana Darurat', $content);
        $this->assertStringContainsString('Rp 7.000.000', $content);
        $this->assertStringContainsString('Sisa 60 hari', $content);
    }

    /**
     * @return array{0: User, 1: Period}
     */
    private function userWithPeriod(): array
    {
        $user = User::factory()->create();
        $period = app(PeriodService::class)->ensurePeriodExists($user);

        return [$user, $period];
    }

    private function transaction(
        User $user,
        Period $period,
        Category $category,
        string $type,
        int $amount,
    ): Transaction {
        return Transaction::create([
            'user_id' => $user->id,
            'period_id' => $period->id,
            'category_id' => $category->id,
            'type' => $type,
            'amount' => $amount,
            'date' => now(),
        ]);
    }
}
