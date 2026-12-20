<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Alur pengajuan berjenjang:
 * Atasan langsung → Verifikasi SPV HRD (kategori) → Manajemen (Direktur) → Tercatat.
 */
class Approval
{
    /** Role yang boleh menjadi atasan langsung penyetuju tahap pertama. */
    public const APPROVER_ROLES = ['leader', 'manager', 'spv_hrd', 'owner'];

    public const PENDING = ['Menunggu', 'Menunggu atasan', 'Menunggu verifikasi HRD', 'Menunggu persetujuan manajemen'];

    public const ACTIVE = [...self::PENDING, 'Terverifikasi', 'Disetujui'];

    public const FINAL = ['Terverifikasi', 'Disetujui'];

    /** Kategori hasil review HRD. Nilai = status absensi yang dicatat. */
    public const CATEGORIES = [
        'Cuti Tahunan' => 'Cuti',
        'Cuti Khusus / Izin' => 'Izin',
        'Sakit' => 'Sakit',
        'Potong Gaji' => 'Izin',
    ];

    public static function roleOf(?int $employeeId): ?string
    {
        return $employeeId ? DB::table('users')->where('employee_id', $employeeId)->value('role') : null;
    }

    public static function hasApprover(object $employee): bool
    {
        return $employee->manager_id && (int) $employee->manager_id !== (int) $employee->id
            && in_array(self::roleOf((int) $employee->manager_id), self::APPROVER_ROLES, true);
    }

    /**
     * Direktur (role owner) yang memberi persetujuan manajemen. Null bila tidak ada akun Direktur,
     * atau bila Direktur sudah menyetujui sebagai atasan langsung / adalah pemohon sendiri
     * (tidak menyetujui dua kali).
     */
    public static function management(int $employeeId, ?int $approverEmployeeId): ?int
    {
        if (in_array('owner', [self::roleOf($employeeId), self::roleOf($approverEmployeeId)], true)) {
            return null;
        }
        $director = DB::table('users')->where('role', 'owner')->whereNotNull('employee_id')->whereNotIn('employee_id', array_filter([$employeeId, $approverEmployeeId]))->orderBy('id')->value('employee_id');

        return $director ? (int) $director : null;
    }

    /** Seluruh bawahan (langsung dan tidak langsung) dari seorang karyawan. */
    public static function subordinates(int $employeeId): array
    {
        $all = [];
        $level = [$employeeId];
        while ($level) {
            $level = DB::table('employees')->whereIn('manager_id', $level)->whereNotIn('id', [$employeeId, ...$all])->pluck('id')->all();
            $all = [...$all, ...$level];
        }

        return $all;
    }

    public static function suggestedCategory(string $type): ?string
    {
        return ['Cuti' => 'Cuti Tahunan', 'Izin' => 'Cuti Khusus / Izin', 'Sakit' => 'Sakit'][$type] ?? null;
    }
}
