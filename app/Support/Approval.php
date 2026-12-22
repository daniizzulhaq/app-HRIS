<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Alur pengajuan berjenjang sesuai jenjang jabatan:
 * Karyawan → Leader, Leader → SPV HRD (supervisor), SPV HRD → Manager, Manager → Direktur;
 * lalu pemeriksaan HRD Personalia (Staff HRD / Payroll, kategori) → verifikasi SPV HRD → persetujuan Direktur → tercatat.
 */
class Approval
{
    /** Role yang boleh menjadi atasan langsung penyetuju tahap pertama. */
    public const APPROVER_ROLES = ['leader', 'manager', 'spv_hrd', 'owner'];

    public const PENDING = ['Menunggu', 'Menunggu atasan', 'Menunggu verifikasi personalia', 'Menunggu verifikasi HRD', 'Menunggu persetujuan manajemen'];

    /** Status yang masih dapat dibatalkan pemohon. */
    public const CANCELLABLE = ['Menunggu atasan', 'Menunggu verifikasi personalia', 'Menunggu verifikasi HRD', 'Menunggu persetujuan manajemen'];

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

    /** Jenjang jabatan untuk menentukan penyetuju: pengajuan naik ke jenjang di atas pemohon. */
    public const RANK = ['employee' => 0, 'hrd_payroll' => 0, 'hrd_legal' => 0, 'leader' => 1, 'spv_hrd' => 2, 'manager' => 3, 'owner' => 4];

    public static function rank(?string $role): int
    {
        return self::RANK[$role] ?? 0;
    }

    /**
     * Atasan penyetuju tahap pertama sesuai jenjang jabatan:
     * - Karyawan / staf: atasan terdekat pada rantai "Atasan langsung" (umumnya Leader-nya);
     * - Leader → SPV HRD, SPV HRD → Manager, Manager → Direktur.
     * Bila jenjang berikutnya tidak ada, naik ke jenjang di atasnya. Pada rantai atasan diutamakan,
     * lalu pemegang jenjang di departemen yang sama, lalu siapa pun pemegang jenjang tersebut.
     */
    public static function approverFor(object $employee): ?int
    {
        $rank = self::rank(self::roleOf((int) $employee->id));
        $chain = self::chain($employee);
        if ($rank === 0) {
            foreach ($chain as $id => $role) {
                if (in_array($role, self::APPROVER_ROLES, true)) {
                    return $id;
                }
            }
        }
        $levels = self::APPROVER_ROLES;
        usort($levels, fn ($a, $b) => self::rank($a) <=> self::rank($b));
        foreach ($levels as $role) {
            if (self::rank($role) <= $rank) {
                continue;
            }
            $inChain = array_search($role, $chain, true);
            if ($inChain !== false) {
                return (int) $inChain;
            }
            $candidate = DB::table('users')->join('employees', 'employees.id', '=', 'users.employee_id')
                ->where('users.role', $role)->where('employees.status', 'Aktif')->where('employees.id', '!=', $employee->id)
                ->orderByRaw('CASE WHEN employees.department_id = ? THEN 0 ELSE 1 END', [$employee->department_id ?? 0])
                ->orderBy('users.id')->value('employees.id');
            if ($candidate) {
                return (int) $candidate;
            }
        }

        return null;
    }

    /** Rantai "Atasan langsung" yang aktif, terdekat lebih dulu: [employee_id => role]. */
    private static function chain(object $employee): array
    {
        $chain = [];
        $seen = [(int) $employee->id];
        $next = $employee->manager_id ? (int) $employee->manager_id : null;
        while ($next && ! in_array($next, $seen, true) && count($seen) < 30) {
            $seen[] = $next;
            $row = DB::table('employees')->where('id', $next)->first(['status', 'manager_id']);
            if (! $row) {
                break;
            }
            if ($row->status === 'Aktif') {
                $chain[$next] = self::roleOf($next);
            }
            $next = $row->manager_id ? (int) $row->manager_id : null;
        }

        return $chain;
    }

    public static function hasApprover(object $employee): bool
    {
        return self::approverFor($employee) !== null;
    }

    /** HRD Personalia (Staff HRD / Payroll) yang dapat memeriksa: bukan pemohon dan bukan atasan penyetuju. */
    public static function personnelAvailable(int $employeeId, ?int $approverEmployeeId): bool
    {
        return DB::table('users')->where('role', 'hrd_payroll')->whereNotNull('employee_id')
            ->whereNotIn('employee_id', array_filter([$employeeId, $approverEmployeeId]))->exists();
    }

    /** SPV HRD yang dapat memverifikasi: bukan pemohon dan bukan yang sudah menyetujui sebagai atasan. */
    public static function hrdAvailable(int $employeeId, ?int $approverEmployeeId): bool
    {
        return DB::table('users')->where('role', 'spv_hrd')->whereNotNull('employee_id')
            ->whereNotIn('employee_id', array_filter([$employeeId, $approverEmployeeId]))->exists();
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
