<?php

namespace App\Services;

use App\Models\Record;
use Illuminate\Support\Facades\DB;

class WarningLetterService
{
    // The caller holds a transaction; payroll inputs use the same month locks as payroll.
    public function sync(Record $letter): void
    {
        $letter = Record::at('disciplinary_letters')->newQuery()->lockForUpdate()->findOrFail($letter->id);
        $old = $letter->payroll_adjustment_id ? DB::table('payroll_adjustments')->where('id', $letter->payroll_adjustment_id)->first() : null;
        $active = $letter->status === 'Diterbitkan' && !str_starts_with((string)$letter->type, 'Surat teguran') && (float)$letter->deduction_amount > 0;
        $data = $active ? [
            'employee_id' => (int)$letter->employee_id, 'month' => $letter->payroll_month, 'type' => 'Potongan',
            'amount' => (float)$letter->deduction_amount, 'notes' => 'Potongan '.$letter->type.' · '.$letter->number,
        ] : null;
        if ($old && $active && (int)$old->employee_id === $data['employee_id'] && $old->month === $data['month'] && (float)$old->amount === $data['amount'] && $old->notes === $data['notes'] && $old->type === 'Potongan') return;
        if (!$old && !$active) return;

        $months = array_unique(array_filter([$old?->month, $data['month'] ?? null]));
        sort($months);
        foreach ($months as $month) app(PayrollService::class)->mutableMonth($month, false);

        if (!$active) {
            $letter->forceFill(['payroll_adjustment_id' => null])->save();
            DB::table('payroll_adjustments')->where('id', $old->id)->delete();
            Activity::log('Membatalkan potongan '.$letter->number, 'Potongan SP', $letter->id);
            Activity::notify(['hrd_payroll'], 'Potongan SP '.$letter->number.' dibatalkan', '/data/adjustments');
            return;
        }
        if ($old) {
            $id = $old->id;
            DB::table('payroll_adjustments')->where('id', $id)->update($data + ['updated_at' => now()]);
        } else {
            $id = DB::table('payroll_adjustments')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $letter->forceFill(['payroll_adjustment_id' => $id])->save();
        }
        Activity::log('Mencatat potongan '.$letter->number.' untuk '.$letter->payroll_month, 'Potongan SP', $letter->id);
        Activity::notify(['hrd_payroll'], 'Potongan SP '.$letter->number.' untuk payroll '.$letter->payroll_month, '/data/adjustments/'.$id);
    }
}
