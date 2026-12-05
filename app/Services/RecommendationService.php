<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;

class RecommendationService
{
    public function __construct(
        private readonly FinancialSummaryService $summaryService,
    ) {}

    /**
     * Rekomendasi keuangan berbasis aturan, dihitung sepenuhnya di server.
     *
     * @return array{content: string}
     */
    public function recommend(User $user): array
    {
        $summary = $this->summaryService->build($user);

        return [
            'content' => implode("\n\n", array_filter([
                $this->overview($summary),
                $this->spendingAdvice($summary),
                $this->incomeAdvice($summary),
                $this->goalAdvice($summary),
                $this->accountAdvice($summary),
            ])),
        ];
    }

    private function overview(array $summary): string
    {
        $income = (float) $summary['pemasukan'];
        $expense = (float) $summary['pengeluaran'];
        $saved = (float) $summary['selisih'];
        $rate = $income > 0 ? ($saved / $income) * 100 : null;

        $lines = [
            '## Ringkasan',
            "- Periode: {$summary['periode']}",
            '- Pemasukan: '.rupiah($income),
            '- Pengeluaran: '.rupiah($expense),
            '- Selisih: '.($saved < 0 ? '-' : '').rupiah(abs($saved)),
        ];

        if ($rate !== null) {
            $lines[] = sprintf('- Rasio tabungan: %.0f%% dari pemasukan', $rate);
        }

        $lines[] = $this->savingsStatus($income, $expense, $saved, $rate);

        return implode("\n", $lines);
    }

    private function savingsStatus(float $income, float $expense, float $saved, ?float $rate): string
    {
        if ($income <= 0 && $expense <= 0) {
            return 'Belum ada transaksi pada periode ini. Catat pemasukan dan pengeluaran agar analisis lebih akurat.';
        }

        if ($income <= 0) {
            return 'Pemasukan belum tercatat, jadi rasio tabungan belum bisa dihitung. Mulai catat pemasukan rutin Anda.';
        }

        if ($saved < 0) {
            return '**Defisit**: pengeluaran melebihi pemasukan sebesar '.rupiah(abs($saved)).'. Fokus utama adalah menyeimbangkan anggaran.';
        }

        if ($rate < 10) {
            return '**Perlu diperketat**: tabungan baru '.number_format($rate, 0, ',', '.').'% dari pemasukan. Targetkan minimal 10%.';
        }

        if ($rate < 20) {
            return '**Cukup baik**: tabungan '.number_format($rate, 0, ',', '.').'% dari pemasukan. Naikkan bertahap menuju 20%.';
        }

        return '**Sehat**: tabungan '.number_format($rate, 0, ',', '.').'% dari pemasukan. Pertahankan dan arahkan ke target.';
    }

    private function spendingAdvice(array $summary): string
    {
        $expense = (float) $summary['pengeluaran'];
        $lines = ['## Menghemat Pengeluaran'];

        if ($expense <= 0) {
            $lines[] = 'Belum ada pengeluaran yang perlu dipangkas pada periode ini.';

            return implode("\n", $lines);
        }

        $categories = array_slice($summary['pengeluaran_per_kategori'], 0, 3);
        $potential = 0.0;

        foreach ($categories as $category) {
            $total = (float) $category['total'];
            $share = $expense > 0 ? ($total / $expense) * 100 : 0;
            $cut = $total * 0.1;
            $potential += $cut;

            $lines[] = sprintf(
                '- **%s (%s%%)**: %s. %s Potongan 10%% = %s/bulan.',
                $category['name'],
                number_format($share, 0, ',', '.'),
                rupiah($total),
                $this->categoryTip($category['name']),
                rupiah($cut),
            );
        }

        if ($potential > 0) {
            $lines[] = 'Total potensi hemat dari tiga kategori teratas: **'.rupiah($potential).'/bulan**.';
        }

        $deficit = (float) $summary['pemasukan'] - $expense;

        if ($deficit < 0) {
            $lines[] = 'Untuk menyeimbangkan anggaran, pengeluaran perlu dipangkas minimal **'.rupiah(abs($deficit)).'**.';
        }

        return implode("\n", $lines);
    }

    private function categoryTip(string $name): string
    {
        $name = mb_strtolower($name);

        return match (true) {
            str_contains($name, 'makan'),
            str_contains($name, 'kuliner'),
            str_contains($name, 'restoran'),
            str_contains($name, 'jajan'),
            str_contains($name, 'kafe') => 'Batasi makan di luar dan masak sendiri beberapa hari per minggu.',
            str_contains($name, 'transport'),
            str_contains($name, 'bensin'),
            str_contains($name, 'bbm'),
            str_contains($name, 'parkir'),
            str_contains($name, 'ojek') => 'Gabungkan perjalanan dan pertimbangkan transportasi umum.',
            str_contains($name, 'belanja'),
            str_contains($name, 'pakaian'),
            str_contains($name, 'fashion') => 'Gunakan daftar belanja dan aturan tunggu 24 jam sebelum membeli.',
            str_contains($name, 'hiburan'),
            str_contains($name, 'langganan'),
            str_contains($name, 'streaming'),
            str_contains($name, 'game') => 'Audit langganan dan pilih satu yang paling sering dipakai.',
            str_contains($name, 'tagihan'),
            str_contains($name, 'listrik'),
            str_contains($name, 'air'),
            str_contains($name, 'internet'),
            str_contains($name, 'pulsa') => 'Cek ulang paket dan matikan perangkat yang tidak terpakai.',
            str_contains($name, 'kesehatan'),
            str_contains($name, 'obat'),
            str_contains($name, 'dokter') => 'Manfaatkan asuransi atau layanan kesehatan yang sudah tersedia.',
            default => 'Tetapkan batas bulanan dan evaluasi setiap minggu.',
        };
    }

    private function incomeAdvice(array $summary): string
    {
        $income = (float) $summary['pemasukan'];
        $expense = (float) $summary['pengeluaran'];
        $categories = $summary['pemasukan_per_kategori'];
        $lines = ['## Meningkatkan Pendapatan'];

        if (empty($categories)) {
            $lines[] = 'Belum ada pemasukan tercatat. Mulai catat sumber pemasukan utama Anda.';
            $lines[] = 'Target awal: pemasukan minimal setara pengeluaran **'.rupiah($expense).'** per periode.';

            return implode("\n", $lines);
        }

        $top = $categories[0];

        if (count($categories) === 1) {
            $lines[] = 'Pemasukan masih bergantung pada satu sumber: **'.$top['name'].'**. Siapkan sumber kedua untuk mengurangi risiko.';
        } else {
            $lines[] = 'Sumber terbesar adalah **'.$top['name'].'** ('.rupiah((float) $top['total']).'). Pertahankan, lalu kembangkan sumber lainnya.';
        }

        $gap = (float) $summary['selisih'];

        if ($gap < 0) {
            $lines[] = 'Target tambahan pendapatan: minimal **'.rupiah(abs($gap)).'/bulan** untuk menutup defisit.';
        } else {
            $lines[] = 'Target tambahan pendapatan: **'.rupiah($income * 0.1).'/bulan** (10% dari pemasukan) untuk mempercepat target.';
        }

        return implode("\n", $lines);
    }

    private function goalAdvice(array $summary): string
    {
        $goals = $summary['target_aktif'];
        $lines = ['## Target & Prioritas'];

        if (empty($goals)) {
            $lines[] = 'Belum ada target aktif. Buat target tabungan atau batas pengeluaran agar anggaran lebih terarah.';

            return implode("\n", $lines);
        }

        usort($goals, function (array $a, array $b): int {
            return ($a['end_date'] ?? '9999-12-31') <=> ($b['end_date'] ?? '9999-12-31');
        });

        foreach (array_slice($goals, 0, 4) as $goal) {
            $lines[] = $this->goalLine($goal);
        }

        return implode("\n", $lines);
    }

    private function goalLine(array $goal): string
    {
        $isCap = in_array($goal['type'], ['expense', 'category'], true);
        $remaining = (float) $goal['remaining'];
        $percentage = (int) $goal['raw_percentage'];

        if ($isCap) {
            return $goal['achieved']
                ? '- **'.$goal['name'].'**: masih dalam batas, sisa ruang '.rupiah($remaining).'.'
                : '- **'.$goal['name'].'**: melebihi batas '.rupiah(abs($remaining)).'. Kurangi pengeluaran terkait.';
        }

        if ($goal['achieved']) {
            return '- **'.$goal['name'].'**: target tercapai ('.$percentage.'%). Alokasikan kelebihan ke target lain.';
        }

        $line = '- **'.$goal['name'].'**: kurang '.rupiah(abs($remaining)).' ('.$percentage.'% tercapai).';
        $timeline = $this->goalTimeline($goal['end_date'] ?? null, $remaining);

        return $timeline === '' ? $line : $line.' '.$timeline;
    }

    private function goalTimeline(?string $endDate, float $remaining): string
    {
        if ($endDate === null) {
            return '';
        }

        $days = (int) now()->startOfDay()->diffInDays(Carbon::parse($endDate)->startOfDay(), false);

        if ($days < 0) {
            return 'Tenggat sudah lewat '.abs($days).' hari.';
        }

        if ($days === 0) {
            return 'Tenggat hari ini.';
        }

        $months = max(1, (int) ceil($days / 30));
        $perMonth = abs($remaining) / $months;

        return 'Sisa '.$days.' hari; sisihkan sekitar '.rupiah($perMonth).'/bulan.';
    }

    private function accountAdvice(array $summary): string
    {
        $accounts = $summary['saldo_dompet'];

        if (empty($accounts)) {
            return '';
        }

        $negative = array_filter($accounts, fn (array $account) => $account['saldo'] < 0);

        if (empty($negative)) {
            $total = array_sum(array_column($accounts, 'saldo'));

            return '## Dompet'."\n".'- Total saldo dompet: **'.rupiah($total).'**. Pertahankan saldo minimum untuk kebutuhan mendesak.';
        }

        $lines = ['## Dompet'];

        foreach ($negative as $account) {
            $lines[] = '- **'.$account['name'].'** bersaldo minus '.rupiah(abs($account['saldo'])).'. Tutup defisit ini sebelum menambah target baru.';
        }

        return implode("\n", $lines);
    }
}
