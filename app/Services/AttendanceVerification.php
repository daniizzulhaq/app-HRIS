<?php

namespace App\Services;

use App\Support\Approval;
use Illuminate\Support\Facades\DB;

/**
 * Absensi mandiri dengan foto + lokasi:
 * absen diterima hanya di dalam radius lokasi kantor yang aktif, lalu disetujui
 * Karyawan: Leader → HRD Payroll → SPV HRD. Staf/pimpinan: langsung SPV HRD.
 * Absensi SPV HRD sendiri disetujui Direktur.
 * Pengguna tidak menyetujui absensi sendiri; staf/pimpinan tetap menunggu bila SPV belum tersedia.
 */
class AttendanceVerification
{
    public const LEADER = 'Menunggu leader';
    public const PAYROLL = 'Menunggu verifikasi payroll';
    public const SPV = 'Menunggu verifikasi SPV';
    public const DIRECTOR = 'Menunggu persetujuan direktur';
    public const VERIFIED = 'Terverifikasi';
    public const REJECTED = 'Ditolak';
    public const PENDING = [self::LEADER, self::PAYROLL, self::SPV, self::DIRECTOR];

    public const DIRECT_SPV_ROLES = ['leader', 'hrd_legal', 'hrd_payroll', 'manager', 'owner'];

    /** Penugasan khusus absensi; alur pengajuan cuti tetap memakai Approval. */
    public static function approverFor(object $employee): ?int
    {
        $role = Approval::roleOf((int) $employee->id);
        if ($role === 'spv_hrd') {
            $director = DB::table('users')->join('employees', 'employees.id', '=', 'users.employee_id')
                ->where('users.role', 'owner')->where('employees.status', 'Aktif')
                ->where('employees.id', '!=', $employee->id)->orderBy('users.id')->value('employees.id');

            return $director ? (int) $director : null;
        }
        if (in_array($role, self::DIRECT_SPV_ROLES, true)) {
            return null;
        }

        return Approval::approverFor($employee);
    }

    /** Jarak dalam meter antara dua titik (haversine). */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $earth = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return (int) round($earth * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    /** Lokasi kantor aktif terdekat beserta jaraknya, atau null bila belum ada lokasi. */
    public static function nearest(float $lat, float $lng): ?array
    {
        $best = null;
        foreach (DB::table('attendance_locations')->where('status', 'Aktif')->get() as $location) {
            $distance = self::distance($lat, $lng, (float) $location->latitude, (float) $location->longitude);
            if (! $best || $distance - $location->radius < $best['distance'] - $best['location']->radius) {
                $best = ['location' => $location, 'distance' => $distance];
            }
        }

        return $best;
    }

    /** Status awal absensi baru. */
    public static function initial(int $employeeId, ?int $approverEmployeeId): string
    {
        $role = Approval::roleOf($employeeId);
        if ($role === 'spv_hrd') {
            return self::DIRECTOR;
        }
        if (in_array($role, self::DIRECT_SPV_ROLES, true)) {
            return self::SPV;
        }

        return $approverEmployeeId ? self::LEADER : self::next($employeeId, $approverEmployeeId, 'leader');
    }

    public static function next(int $employeeId, ?int $approverEmployeeId, string $after): string
    {
        if ($after === 'leader' && Approval::personnelAvailable($employeeId, $approverEmployeeId)) {
            return self::PAYROLL;
        }
        if (in_array($after, ['leader', 'payroll'], true) && Approval::hrdAvailable($employeeId, $approverEmployeeId)) {
            return self::SPV;
        }

        return self::VERIFIED;
    }

    /** Tahap yang dapat diputuskan pengguna saat ini, atau null. */
    public static function stage(object $row): ?string
    {
        $user = auth()->user();
        if (! $row->clock_out || (int) $row->employee_id === (int) $user->employee_id) {
            return null;
        }

        return match (true) {
            $row->verification === self::LEADER && $row->clock_out && (int) $row->approver_employee_id === (int) $user->employee_id => 'leader',
            $row->verification === self::PAYROLL && $user->role === 'hrd_payroll' => 'payroll',
            $row->verification === self::SPV && $user->role === 'spv_hrd'
                && (! $row->approver_employee_id || (int) $row->leader_by !== (int) $user->id) => 'spv',
            $row->verification === self::DIRECTOR && $user->role === 'owner' && $row->approver_employee_id
                && (int) $row->approver_employee_id === (int) $user->employee_id => 'director',
            default => null,
        };
    }

    /** Absensi yang menunggu keputusan pengguna saat ini. */
    public static function queue()
    {
        $user = auth()->user();
        $query = DB::table('attendances')->join('employees', 'employees.id', '=', 'attendances.employee_id')
            ->select('attendances.*', 'employees.name', 'employees.employee_number')
            ->whereNotNull('attendances.clock_out')
            ->where('attendances.employee_id', '!=', (int) $user->employee_id);

        return $query->where(function ($q) use ($user) {
            $q->where(fn ($q) => $q->where('verification', self::LEADER)->whereNotNull('clock_out')->where('approver_employee_id', (int) $user->employee_id));
            if ($user->role === 'hrd_payroll') {
                $q->orWhere('verification', self::PAYROLL);
            }
            if ($user->role === 'spv_hrd') {
                $q->orWhere(fn ($q) => $q->where('verification', self::SPV)->where(fn ($q) => $q->whereNull('approver_employee_id')->orWhereNull('leader_by')->orWhere('leader_by', '!=', $user->id)));
            }
            if ($user->role === 'owner') {
                $q->orWhere(fn ($q) => $q->where('verification', self::DIRECTOR)->whereNotNull('approver_employee_id')->where('approver_employee_id', (int) $user->employee_id));
            }
        })->orderBy('date')->orderBy('employees.name');
    }
}
