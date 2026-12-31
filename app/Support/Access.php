<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;

class Access
{
    public const ROLES = ['hrd_payroll' => 'Staff HRD / Payroll', 'hrd_legal' => 'Staff HRD / Legal', 'spv_hrd' => 'SPV HRD', 'manager' => 'Manager', 'owner' => 'Owner / Direktur', 'employee' => 'Karyawan', 'leader' => 'Leader'];

    public static function can(string $area, bool $write = false): bool
    {
        if ($area === 'attendance' && ! $write && auth()->user()?->role === 'hrd_legal') {
            return true;
        }
        if ($area === 'employees' && $write) {
            return in_array(auth()->user()?->role, ['spv_hrd', 'hrd_payroll'], true);
        }
        // Tautan akun lama hanya mengarahkan ke pengelolaan melalui Data karyawan.
        if ($area === 'accounts') {
            return ! $write && in_array(auth()->user()?->role, ['spv_hrd', 'hrd_payroll'], true);
        }
        $read = ['employees' => ['hrd_payroll', 'manager', 'owner', 'spv_hrd'], 'organization' => ['hrd_payroll', 'manager', 'owner'], 'attendance' => ['hrd_payroll', 'manager', 'owner', 'employee', 'spv_hrd', 'leader'], 'requests' => array_keys(self::ROLES), 'contracts' => ['hrd_payroll', 'owner'], 'documents' => ['hrd_payroll', 'owner'], 'payroll' => ['hrd_payroll', 'spv_hrd', 'owner'], 'compensation' => ['hrd_payroll', 'spv_hrd', 'owner'], 'compliance' => ['hrd_legal', 'owner'], 'legal' => ['hrd_legal', 'spv_hrd', 'owner'], 'policies' => ['spv_hrd', 'hrd_legal', 'owner'], 'letters' => ['hrd_payroll', 'owner'], 'performance' => ['manager', 'spv_hrd', 'owner', 'employee', 'leader'], 'indicators' => ['manager', 'spv_hrd', 'owner'], 'recruitment' => ['hrd_legal', 'owner'], 'reports' => ['hrd_payroll', 'hrd_legal', 'spv_hrd', 'manager', 'owner'], 'settings' => ['spv_hrd', 'owner'], 'audit' => ['spv_hrd', 'owner'], 'accounts' => ['spv_hrd']];
        $writers = ['employees' => ['hrd_payroll'], 'organization' => ['hrd_payroll'], 'attendance' => ['hrd_payroll', 'spv_hrd'], 'requests' => array_keys(self::ROLES), 'contracts' => ['hrd_payroll'], 'documents' => ['hrd_payroll'], 'payroll' => ['hrd_payroll'], 'compensation' => ['hrd_payroll'], 'compliance' => ['hrd_legal'], 'legal' => ['hrd_legal'], 'policies' => ['spv_hrd', 'hrd_legal'], 'letters' => ['hrd_payroll'], 'performance' => ['manager'], 'indicators' => ['spv_hrd'], 'recruitment' => ['hrd_legal'], 'settings' => ['spv_hrd'], 'accounts' => ['spv_hrd']];

        return in_array(auth()->user()?->role, ($write ? $writers : $read)[$area] ?? [], true);
    }

    public static function employees(): Builder
    {
        $u = auth()->user();

        // Manager melihat seluruh bawahan berjenjang; Leader melihat anggota timnya dan dirinya sendiri.
        return Employee::query()->when($u->role === 'manager', fn ($q) => $q->whereKey(Approval::subordinates((int) $u->employee_id)))->when($u->role === 'leader', fn ($q) => $q->where(fn ($q) => $q->where('manager_id', $u->employee_id)->orWhere('id', $u->employee_id)))->when(in_array($u->role, ['employee', 'hrd_legal'], true), fn ($q) => $q->whereKey($u->employee_id));
    }

    public static function assertEmployee(int $id, bool $ownAllowed = false): void
    {
        if ($ownAllowed && $id === auth()->user()->employee_id) {
            return;
        }
        abort_unless(self::employees()->whereKey($id)->exists(), 403);
    }
}
