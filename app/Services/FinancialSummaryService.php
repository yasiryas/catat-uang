<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Goal;
use App\Models\Transaction;
use App\Models\User;

class FinancialSummaryService
{
    public function __construct(
        private readonly PeriodService $periodService,
        private readonly GoalService $goalService,
    ) {}

    /**
     * Ringkasan keuangan user untuk periode berjalan.
     *
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $period = $this->periodService->ensurePeriodExists($user);

        $income = (float) Transaction::forUser($user)
            ->where('period_id', $period->id)->where('type', 'income')->sum('amount');
        $expense = (float) Transaction::forUser($user)
            ->where('period_id', $period->id)->where('type', 'expense')->sum('amount');

        $expenseByCategory = Transaction::forUser($user)
            ->where('period_id', $period->id)->where('type', 'expense')
            ->selectRaw('category_id, SUM(amount) as total')
            ->with('category')
            ->groupBy('category_id')
            ->get()
            ->map(fn ($row) => ['name' => $row->category?->name ?? 'Tanpa kategori', 'total' => (float) $row->total])
            ->sortByDesc('total')
            ->values();

        $incomeByCategory = Transaction::forUser($user)
            ->where('period_id', $period->id)->where('type', 'income')
            ->selectRaw('category_id, SUM(amount) as total')
            ->with('category')
            ->groupBy('category_id')
            ->get()
            ->map(fn ($row) => ['name' => $row->category?->name ?? 'Tanpa kategori', 'total' => (float) $row->total])
            ->sortByDesc('total')
            ->values();

        $goals = Goal::with(['period', 'category', 'account'])
            ->forUser($user)
            ->where('is_active', true)
            ->latest()
            ->get()
            ->map(fn (Goal $goal) => array_merge(
                [
                    'name' => $goal->name,
                    'type' => $goal->type,
                    'end_date' => $goal->end_date?->toDateString(),
                ],
                $this->goalService->progressFor($goal)
            ))
            ->values();

        $accounts = Account::forUser($user)->get();
        $saldos = Transaction::forUser($user)
            ->whereIn('account_id', $accounts->modelKeys())
            ->whereIn('type', ['income', 'expense'])
            ->selectRaw("account_id, SUM(CASE WHEN type = 'income' THEN amount ELSE -amount END) as saldo")
            ->groupBy('account_id')
            ->pluck('saldo', 'account_id');

        $accountSaldos = $accounts
            ->map(fn (Account $account) => [
                'name' => $account->name,
                'type' => $account->type,
                'saldo' => (float) ($saldos[$account->id] ?? 0),
            ])
            ->values();

        return [
            'periode' => $period->name,
            'pemasukan' => $income,
            'pengeluaran' => $expense,
            'selisih' => $income - $expense,
            'pengeluaran_per_kategori' => $expenseByCategory->toArray(),
            'pemasukan_per_kategori' => $incomeByCategory->toArray(),
            'target_aktif' => $goals->toArray(),
            'saldo_dompet' => $accountSaldos->toArray(),
        ];
    }
}
