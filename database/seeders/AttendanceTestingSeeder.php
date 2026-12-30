<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Enam akun uji awal: empat identitas dari foto, satu Leader dan satu Karyawan. */
class AttendanceTestingSeeder extends Seeder
{
    // Nomor finger dan golongan dipertahankan sebagai referensi sumber;
    // aplikasi belum mempunyai kolom/integrasi fingerprint.
    public const ACCOUNTS = [
        ['name' => 'Suyanto', 'number' => '70010002', 'finger' => '70003', 'grade' => 'H0', 'source_section' => 'DIREKSI', 'source_position' => 'DIREKTUR', 'role' => 'owner', 'email' => 'suyanto@ibl.test', 'department' => 'Direksi', 'code' => 'DIR', 'position' => 'Direktur', 'manager' => null],
        ['name' => 'Mia Sumiati', 'number' => '80010133', 'finger' => '20894', 'grade' => 'H1', 'source_section' => 'STAFF', 'source_position' => 'SPV HRD', 'role' => 'spv_hrd', 'email' => 'mia.sumiati@ibl.test', 'department' => 'HRD', 'code' => 'HRD', 'position' => 'SPV HRD', 'manager' => '70010002'],
        ['name' => 'Trisna Evaluvi Purba', 'number' => '80010165', 'finger' => '30115', 'grade' => 'H1', 'source_section' => 'HRD', 'source_position' => 'ADMIN HRD', 'role' => 'hrd_payroll', 'email' => 'trisna.purba@ibl.test', 'department' => 'HRD', 'code' => 'HRD', 'position' => 'Staff HRD / Payroll', 'manager' => '80010133'],
        ['name' => 'Annisa Nurul Aulia', 'number' => '80010166', 'finger' => '30117', 'grade' => 'H1', 'source_section' => 'STAFF', 'source_position' => 'HRD', 'role' => 'hrd_legal', 'email' => 'annisa.aulia@ibl.test', 'department' => 'HRD', 'code' => 'HRD', 'position' => 'Staff HRD / Legal', 'manager' => '80010133'],
        ['name' => 'Leader Testing', 'number' => 'TEST-LDR-001', 'finger' => null, 'grade' => null, 'source_section' => 'Data uji tambahan', 'source_position' => 'Leader', 'role' => 'leader', 'email' => 'leader@ibl.test', 'department' => 'Operasional', 'code' => 'OPS', 'position' => 'Leader', 'manager' => '80010133'],
        ['name' => 'Karyawan Testing', 'number' => 'TEST-KRY-001', 'finger' => null, 'grade' => null, 'source_section' => 'Data uji tambahan', 'source_position' => 'Karyawan', 'role' => 'employee', 'email' => 'karyawan@ibl.test', 'department' => 'Operasional', 'code' => 'OPS', 'position' => 'Karyawan', 'manager' => 'TEST-LDR-001'],
    ];

    public function run(): void
    {
        $disk = Storage::disk('local');
        $path = 'testing-accounts/passwords.json';
        $passwords = $disk->exists($path) ? json_decode($disk->get($path), true, 512, JSON_THROW_ON_ERROR) : [];
        foreach (self::ACCOUNTS as $account) {
            $passwords[$account['email']] ??= 'Ibl!'.Str::random(16);
        }
        // Save before inserting, so credentials remain available if the process is interrupted.
        $disk->put($path, json_encode($passwords, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($passwords) {
            $employees = [];
            foreach (self::ACCOUNTS as $a) {
                $employee = Employee::where('employee_number', $a['number'])->orWhere('email', $a['email'])->first();
                $user = User::where('email', $a['email'])->first();
                if ($employee || $user) {
                    if (! $employee || ! $user || $employee->employee_number !== $a['number'] || $employee->email !== $a['email']
                        || $employee->name !== $a['name'] || $user->name !== $a['name'] || $user->role !== $a['role'] || (int) $user->employee_id !== (int) $employee->id) {
                        throw new RuntimeException('Bentrok akun/NIPL '.$a['number'].'. Tidak ada data yang diubah.');
                    }
                    $employees[$a['number']] = $employee->id;
                    continue; // Preserve password, hierarchy, profile and attendance on reruns.
                }
                $department = DB::table('departments')->where('name', $a['department'])->orWhere('code', $a['code'])->first();
                if ($department && ($department->name !== $a['department'] || $department->code !== $a['code'])) {
                    throw new RuntimeException('Nama/kode departemen bentrok: '.$a['department']);
                }
                $stamp = ['created_at' => now(), 'updated_at' => now()];
                $departmentId = $department?->id ?? DB::table('departments')->insertGetId(['name' => $a['department'], 'code' => $a['code'], 'description' => 'Departemen untuk akun uji absensi dari foto'] + $stamp);
                $positionId = DB::table('positions')->where('department_id', $departmentId)->where('name', $a['position'])->value('id')
                    ?? DB::table('positions')->insertGetId(['name' => $a['position'], 'department_id' => $departmentId, 'level' => $a['role'] === 'owner' ? 5 : ($a['role'] === 'spv_hrd' ? 3 : 1)] + $stamp);
                $shiftId = DB::table('shifts')->where('name', 'Reguler Uji Absensi')->value('id')
                    ?? DB::table('shifts')->insertGetId(['name' => 'Reguler Uji Absensi', 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 10] + $stamp);
                $employee = Employee::create(['employee_number' => $a['number'], 'name' => $a['name'], 'email' => $a['email'],
                    'department_id' => $departmentId, 'position_id' => $positionId, 'shift_id' => $shiftId,
                    'manager_id' => $a['manager'] ? $employees[$a['manager']] : null,
                    'joined_at' => '2026-12-01', 'employment_type' => 'PKWTT', 'status' => 'Aktif', 'gender' => 'Belum diisi', 'marital_status' => 'Belum diisi']);
                User::create(['name' => $a['name'], 'email' => $a['email'], 'role' => $a['role'], 'employee_id' => $employee->id, 'password' => $passwords[$a['email']]]);
                $employees[$a['number']] = $employee->id;
            }
        });
        $this->command?->info(count(self::ACCOUNTS).' akun uji tersedia. Password awal privat: storage/app/private/'.$path);
    }
}
