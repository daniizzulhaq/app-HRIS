<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GovernmentReportingSchedule
{
    // Internal reporting calendar supplied by the company.
    public const TYPES = [
        'Laporan LKPM' => 'Per triwulan',
        'Laporan SIINas' => 'Per triwulan',
        'Laporan Limbah B3' => 'Per triwulan',
        'Laporan UKL UPL' => 'Per semester',
        'Laporan LKU' => 'Per semester',
        'Laporan SIINas (IKI)' => 'Per bulan',
        'Laporan Izin Genset' => 'Per tahun',
    ];

    // Quarterly reports due by the end of the month after the quarter instead of days 1–10.
    public const END_OF_MONTH_QUARTERLY = ['Laporan Limbah B3'];

    public function entries(int $year): array
    {
        if ($year < 2000 || $year > 2100) throw ValidationException::withMessages(['schedule_year' => 'Tahun harus antara 2000 dan 2100.']);
        $entries = [];
        foreach (self::TYPES as $type => $frequency) {
            $count = match ($frequency) { 'Per triwulan' => 4, 'Per semester' => 2, 'Per bulan' => 12, default => 1 };
            for ($index = 1; $index <= $count; $index++) {
                $opens = null;
                if ($frequency === 'Per triwulan' || $frequency === 'Per semester') {
                    $length = $frequency === 'Per triwulan' ? 3 : 6;
                    $start = CarbonImmutable::create($year, ($index - 1) * $length + 1, 1)->locale('id');
                    $end = $start->addMonths($length - 1);
                    $reporting = $start->addMonths($length);
                    $slot = ($length === 3 ? 'Q' : 'S').$index;
                    $label = ($length === 3 ? 'Triwulan '.['I', 'II', 'III', 'IV'][$index - 1] : 'Semester '.['I', 'II'][$index - 1]).' '.$year.' ('.$start->translatedFormat('F').' - '.$end->translatedFormat('F').')';
                    $endOfMonth = $length === 6 || in_array($type, self::END_OF_MONTH_QUARTERLY, true);
                    $deadline = $endOfMonth ? $reporting->endOfMonth() : $reporting->day(10);
                    if (!$endOfMonth) $opens = $reporting->toDateString();
                    $window = $endOfMonth ? 'Akhir '.$reporting->locale('id')->translatedFormat('F Y').' ('.$deadline->day.')' : '1–10 '.$reporting->locale('id')->translatedFormat('F Y');
                } elseif ($frequency === 'Per bulan') {
                    $reporting = CarbonImmutable::create($year, $index, 1)->locale('id');
                    $slot = sprintf('%02d', $index);
                    $label = $reporting->translatedFormat('F Y');
                    $opens = $reporting->day(12)->toDateString();
                    $deadline = $reporting->day(23);
                    $window = '12–23 '.$reporting->translatedFormat('F Y');
                } else {
                    $slot = 'YEAR';
                    $label = 'Tahun pelaporan '.$year;
                    $deadline = CarbonImmutable::create($year, 1, 31);
                    $window = 'Akhir Januari '.$year.' (31)';
                }
                $entries[] = ['type' => $type, 'frequency' => $frequency, 'reporting_year' => $year, 'reporting_slot' => $slot, 'period' => $label, 'opens_at' => $opens, 'deadline' => $deadline->toDateString(), 'window' => $window, 'schedule_key' => hash('sha256', $type.'|'.$year.'|'.$slot)];
            }
        }
        return $entries;
    }

    public function find(string $type, int $year, string $slot): array
    {
        foreach ($this->entries($year) as $entry) {
            if ($entry['type'] === $type && $entry['reporting_slot'] === $slot) return $entry;
        }
        throw ValidationException::withMessages(['schedule_slot' => 'Periode tidak sesuai dengan jenis laporan.']);
    }

    public function generate(int $year): array
    {
        return DB::transaction(function () use ($year) {
            $added = 0;
            $skipped = 0;
            foreach ($this->entries($year) as $entry) {
                if (DB::table('compliance_reports')->where('type', $entry['type'])->where('period', $entry['period'])->exists()) {
                    $skipped++;
                    continue;
                }
                $inserted = DB::table('compliance_reports')->insertOrIgnore([
                    'type' => $entry['type'], 'period' => $entry['period'], 'opens_at' => $entry['opens_at'], 'deadline' => $entry['deadline'],
                    'reporting_year' => $year, 'reporting_slot' => $entry['reporting_slot'], 'schedule_key' => $entry['schedule_key'],
                    'status' => 'Belum dilaporkan', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $inserted ? $added++ : $skipped++;
            }
            Activity::log('Membuat agenda pelaporan '.$year.': '.$added.' baru, '.$skipped.' sudah ada', 'Administrasi pemerintah');
            return compact('added', 'skipped');
        });
    }
}
