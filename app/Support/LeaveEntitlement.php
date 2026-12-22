<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Hak cuti tahunan per tahun kalender:
 * - tahun pertama bekerja belum ada hak cuti;
 * - pada tahun genap 1 tahun bekerja, hak cuti proporsional = kuota × (12 − bulan ulang tahun kerja) / 12,
 *   berlaku mulai bulan berikutnya (masuk Juni 2025 → Juni 2026 dapat 6 hari, berlaku Juli 2026);
 * - tahun-tahun berikutnya mendapat kuota penuh mulai Januari (12 hari pada Januari 2027).
 */
class LeaveEntitlement
{
    /** @return array{days:int, from:?CarbonImmutable, eligible_at:CarbonImmutable, prorated:bool} */
    public static function forYear(object $employee, int $year): array
    {
        $quota = (int) ($employee->leave_quota ?? 12);
        $eligible = CarbonImmutable::parse($employee->joined_at)->startOfDay()->addYear();
        if ($year < $eligible->year) {
            return ['days' => 0, 'from' => null, 'eligible_at' => $eligible, 'prorated' => false];
        }
        if ($year === $eligible->year) {
            $days = intdiv($quota * (12 - $eligible->month), 12);
            return ['days' => $days, 'from' => $days ? $eligible->startOfMonth()->addMonth() : null, 'eligible_at' => $eligible, 'prorated' => true];
        }

        return ['days' => $quota, 'from' => CarbonImmutable::create($year, 1, 1), 'eligible_at' => $eligible, 'prorated' => false];
    }

    /** Hari kerja yang tidak dapat memakai cuti tahunan karena jatuh sebelum hak cuti berlaku pada tahun itu. */
    public static function usableFrom(object $employee, int $year): ?string
    {
        return self::forYear($employee, $year)['from']?->toDateString();
    }
}
