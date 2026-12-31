<?php

namespace App\Services;

use App\Models\Employee;
use App\Support\Approval;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollService
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['payroll' => $message]);
    }

    // Call inside a transaction. Every writer locks the same month row before changing payroll inputs.
    public function mutableMonth(string $month, bool $attendance = true): PayrollPeriod
    {
        PayrollPeriod::firstOrCreate(['month' => $month]);
        $p = PayrollPeriod::where('month', $month)->lockForUpdate()->firstOrFail();
        if ($p->status !== 'Draft') {
            $this->fail('Periode '.$month.' sudah direview atau dikunci.');
        }
        if ($attendance && $p->attendance_validated_at) {
            $this->fail('Rekap '.$month.' telah divalidasi. HRD perlu membuka validasi sebelum mengubah data.');
        }
        if (! $attendance && $p->generated_at) {
            $p->items()->delete();
            $p->update(['generated_at' => null, 'policy_snapshot' => null]);
        }

        return $p;
    }

    public function policy(string $month): object
    {
        $start = Carbon::parse($month.'-01');
        $end = $start->copy()->endOfMonth();
        $q = DB::table('payroll_policies')->where('effective_from', '<=', $start->toDateString())->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $end->toDateString()));
        if ($q->count() !== 1) {
            $this->fail('Harus ada tepat satu kebijakan yang berlaku untuk seluruh bulan '.$month.'.');
        }

        return $q->first();
    }

    public function validatePolicy(array $data, ?int $id): void
    {
        if (! empty($data['effective_until']) && $data['effective_until'] < $data['effective_from']) {
            $this->fail('Tanggal akhir kebijakan harus setelah tanggal mulai.');
        }
        $overlap = DB::table('payroll_policies')->when($id, fn ($q) => $q->where('id', '!=', $id))->where('effective_from', '<=', $data['effective_until'] ?? '9999-12-31')->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $data['effective_from']))->exists();
        if ($overlap) {
            $this->fail('Periode kebijakan tumpang tindih. Akhiri kebijakan sebelumnya terlebih dahulu.');
        }
        $validate = function ($rows, $tax = true) {
            if (! is_array($rows) || ! count($rows)) {
                $this->fail('Tabel tarif harus berisi pasangan [batas kumulatif, tarif].');
            }
            $previous = -1;
            foreach ($rows as $row) {
                if (! is_array($row) || count($row) !== 2 || ! is_numeric($row[0]) || ! is_numeric($row[1]) || $row[0] <= $previous || $row[1] < 0 || $row[1] > ($tax ? 1 : 10)) {
                    $this->fail('Tabel tarif harus urut naik dan nilai tarif berada pada rentang yang valid.');
                }
                $previous = $row[0];
            }
            if ($tax && $previous < 999999999999) {
                $this->fail('Baris terakhir tarif pajak harus mencakup batas atas 999999999999.');
            }
        };
        $ter = json_decode($data['ter_brackets'], true);
        foreach (['A', 'B', 'C'] as $c) {
            $validate($ter[$c] ?? null);
        }
        $validate(json_decode($data['annual_brackets'], true));
        $validate(json_decode($data['overtime_rest_tiers'], true), false);
        $holidays = json_decode($data['holidays'], true);
        if (! is_array($holidays) || ! array_is_list($holidays)) {
            $this->fail('Hari libur harus berupa array tanggal.');
        }
        foreach ($holidays as $date) {
            if (! is_string($date) || ! Carbon::hasFormat($date, 'Y-m-d')) {
                $this->fail('Format tanggal hari libur harus YYYY-MM-DD.');
            }
        }
    }

    public function workingDay(Carbon $day, object $policy): bool
    {
        return $day->isWeekday() && ! in_array($day->toDateString(), json_decode($policy->holidays, true));
    }

    public function validateAttendance(PayrollPeriod $period, bool $record = true): void
    {
        $start = Carbon::parse($period->month.'-01');
        $end = $start->copy()->endOfMonth();
        if ($end->isFuture()) {
            $this->fail('Validasi rekap dilakukan setelah periode berakhir.');
        }
        if (DB::table('leave_requests')->whereIn('status', Approval::PENDING)->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists()) {
            $this->fail('Selesaikan seluruh pengajuan yang menunggu pada periode ini.');
        }
        $waiting = DB::table('attendances')->whereIn('verification', AttendanceVerification::PENDING)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->count();
        if ($waiting) {
            $this->fail('Masih ada '.$waiting.' absensi yang menunggu persetujuan Leader / HRD Payroll / SPV HRD / Direktur pada periode ini.');
        }
        $policy = $this->policy($period->month);
        foreach ($this->eligible($period->month)->get() as $e) {
            $days = DB::table('attendances')->where('employee_id', $e->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->get()->keyBy('date');
            $leave = DB::table('leave_requests')->where('employee_id', $e->id)->whereIn('status', ['Terverifikasi', 'Disetujui'])->where('type', '!=', 'Lembur')->where('start_date', '<=', $end)->where('end_date', '>=', $start)->get();
            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                if ($day->lt($e->joined_at) || ($e->ended_at && $day->gt($e->ended_at)) || ! $this->workingDay($day, $policy)) {
                    continue;
                }
                $attendanceRow = $days->get($day->toDateString());
                $off = $leave->contains(fn ($l) => $l->start_date <= $day->toDateString() && $l->end_date >= $day->toDateString());
                if (! $attendanceRow && ! $off) {
                    $this->fail('Rekap belum lengkap: '.$e->name.', '.$day->format('d/m/Y').'. Catat absensi / alpa atau selesaikan pengajuan.');
                }
                if ($attendanceRow && $attendanceRow->status === 'Hadir' && (! $attendanceRow->clock_in || ! $attendanceRow->clock_out)) {
                    $this->fail('Jam masuk / pulang belum lengkap: '.$e->name.', '.$day->format('d/m/Y').'.');
                }
            }
        }
        if ($record) {
            $period->update(['attendance_validated_at' => now(), 'validated_by' => auth()->id()]);
            Activity::log('Memvalidasi rekap', 'payroll', $period->id);
            Activity::notify(['hrd_payroll'], 'Rekap '.$period->month.' siap dihitung', '/payroll/'.$period->id);
        }
    }

    public function eligible(string $month)
    {
        $start = Carbon::parse($month.'-01');
        $end = $start->copy()->endOfMonth();

        return Employee::with('compensation')->where('joined_at', '<=', $end)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start));
    }

    public function recap(string $month)
    {
        $start = Carbon::parse($month.'-01');
        $end = $start->copy()->endOfMonth();
        $policy = $this->policy($month);
        $attendance = DB::table('attendances')->whereBetween('date', [$start->toDateString(), $end->toDateString()])->get()->groupBy('employee_id');
        $requests = DB::table('leave_requests')->where('start_date', '<=', $end)->where('end_date', '>=', $start)->get()->groupBy('employee_id');

        return $this->eligible($month)->orderBy('name')->get()->map(function ($e) use ($start, $end, $policy, $attendance, $requests) {
            $days = $attendance->get($e->id, collect())->keyBy('date');
            $leaves = $requests->get($e->id, collect());
            $result = ['id' => $e->id, 'number' => $e->employee_number, 'name' => $e->name, 'working' => 0, 'present' => 0, 'leave' => 0, 'permit' => 0, 'sick' => 0, 'absent' => 0, 'missing' => 0, 'incomplete' => 0, 'late' => 0, 'pending' => $leaves->whereIn('status', Approval::PENDING)->count(), 'overtime' => $leaves->where('type', 'Lembur')->whereIn('status', ['Terverifikasi', 'Disetujui'])->sum('hours')];
            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                if ($day->lt($e->joined_at) || ($e->ended_at && $day->gt($e->ended_at)) || !$this->workingDay($day, $policy)) { continue; }
                $result['working']++;
                $a = $days->get($day->toDateString());
                if (!$a) {
                    $leave = $leaves->first(fn ($l) => $l->type !== 'Lembur' && in_array($l->status, ['Terverifikasi', 'Disetujui']) && $l->start_date <= $day->toDateString() && $l->end_date >= $day->toDateString());
                    if ($leave) {
                        $key = ['Cuti' => 'leave', 'Izin' => 'permit', 'Sakit' => 'sick'][$leave->type];
                        $result[$key]++;
                    } else { $result['missing']++; }
                    continue;
                }
                $key = ['Hadir' => 'present', 'Cuti' => 'leave', 'Izin' => 'permit', 'Sakit' => 'sick', 'Alpa' => 'absent'][$a->status] ?? 'missing';
                $result[$key]++;
                if ($a->status === 'Hadir') {
                    $result['late'] += $a->late_minutes;
                    if (!$a->clock_in || !$a->clock_out) { $result['incomplete']++; }
                }
            }

            return (object) $result;
        });
    }

    public function generate(PayrollPeriod $p): void
    {
        if ($p->status !== 'Draft' || ! $p->attendance_validated_at) {
            $this->fail('Validasi absensi HRD diperlukan sebelum perhitungan payroll.');
        }
        $policy = $this->policy($p->month);
        if (! $policy->verified) {
            $this->fail('Kebijakan periode ini belum diverifikasi oleh HRD / Legal atau SPV HRD.');
        }
        $this->validateAttendance($p, false);
        $this->validatePolicy((array) $policy, $policy->id);
        $start = Carbon::parse($p->month.'-01');
        $end = $start->copy()->endOfMonth();
        $employees = $this->eligible($p->month)->get();
        if ($employees->isEmpty()) {
            $this->fail('Tidak ada karyawan pada periode ini.');
        }
        // Enforce chronological processing for an auditable annual tax reconciliation.
        if (PayrollPeriod::where('month', '>', $p->month)->where('status', '!=', 'Draft')->exists()) {
            $this->fail('Selesaikan payroll secara berurutan. Terdapat periode berikutnya yang sudah direview.');
        }
        if (PayrollPeriod::where('month', '<', $p->month)->where('month', '>=', $start->format('Y').'-01')->where(fn ($q) => $q->whereNull('published_at'))->exists()) {
            $this->fail('Terbitkan seluruh periode sebelumnya dalam tahun ini terlebih dahulu.');
        }
        $p->items()->delete();
        foreach ($employees as $e) {
            $c = $e->compensation;
            if (! $c) {
                $this->fail('Komponen gaji '.$e->name.' belum diisi.');
            }
            $base = (float) $c->basic_salary;
            $fixed = (float) $c->fixed_allowance;
            $meal = (float) $c->meal_allowance;
            $transport = (float) $c->transport_allowance;
            if (($base + $fixed) < $policy->minimum_wage) {
                $this->fail('Gaji pokok + tunjangan tetap '.$e->name.' di bawah standar upah pada kebijakan.');
            }
            $workdays = 0;
            $activeDays = 0;
            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                if ($this->workingDay($day, $policy)) {
                    $workdays++;
                    if ($day->gte($e->joined_at) && (! $e->ended_at || $day->lte($e->ended_at))) {
                        $activeDays++;
                    }
                }
            }
            if (! $workdays) {
                $this->fail('Kalender periode tidak mempunyai hari kerja.');
            }
            $factor = $activeDays / $workdays;
            $regular = round(($base + $fixed + $meal + $transport) * $factor);
            $attendance = DB::table('attendances')->where('employee_id', $e->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->get();
            $late = (int) $attendance->sum('late_minutes');
            $absent = $attendance->where('status', 'Alpa')->count();
            // Pengajuan yang dikategorikan HRD sebagai "Potong Gaji" dipotong seperti hari alpa.
            foreach (DB::table('leave_requests')->where('employee_id', $e->id)->where('category', 'Potong Gaji')->whereIn('status', Approval::FINAL)->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->get() as $unpaid) {
                for ($day = Carbon::parse(max($unpaid->start_date, $start->toDateString())); $day->lte(Carbon::parse(min($unpaid->end_date, $end->toDateString()))); $day->addDay()) {
                    if ($this->workingDay($day, $policy) && $day->gte($e->joined_at) && (! $e->ended_at || $day->lte($e->ended_at))) {
                        $absent++;
                    }
                }
            }
            $overtime = 0;
            $hours = 0;
            $requests = DB::table('leave_requests')->where('employee_id', $e->id)->where('type', 'Lembur')->whereIn('status', ['Terverifikasi', 'Disetujui'])->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])->get();
            foreach ($requests as $request) {
                $h = (float) $request->hours;
                $hours += $h;
                $multiplier = 0;
                if ($this->workingDay(Carbon::parse($request->start_date), $policy)) {
                    $multiplier = min(1, $h) * $policy->overtime_first + max(0, $h - 1) * $policy->overtime_next;
                } else {
                    $previous = 0;
                    foreach (json_decode($policy->overtime_rest_tiers, true) as [$cap,$rate]) {
                        $multiplier += max(0, min($h, $cap) - $previous) * $rate;
                        $previous = $cap;
                    }
                }
                $overtime += round(($base + $fixed) / $policy->overtime_divisor * $multiplier);
            }
            $adjustments = DB::table('payroll_adjustments')->where('employee_id', $e->id)->where('month', $p->month)->get();
            $bonus = (float) $adjustments->whereIn('type', ['Bonus', 'Insentif'])->sum('amount');
            $other = (float) $adjustments->whereIn('type', ['Kasbon', 'Potongan'])->sum('amount');
            $thr = 0;
            $months = (int) $e->joined_at->diffInMonths($end);
            foreach ($adjustments->where('type', 'THR') as $a) {
                if ($months >= 1) {
                    $thr += round(($base + $fixed) * min(12, $months) / 12 * $policy->thr_multiplier * $a->amount);
                }
            }
            $gross = $regular + $overtime + $bonus + $thr;
            $basis = $base + $fixed;
            $health = round(min(max($basis, $policy->minimum_wage), $policy->health_cap) * $policy->health_employee_rate);
            $jht = round($basis * $policy->jht_employee_rate);
            $jp = round(min($basis, $policy->pension_cap) * $policy->jp_employee_rate);
            $employerHealth = round(min(max($basis, $policy->minimum_wage), $policy->health_cap) * $policy->health_employer_rate);
            $jkk = round($basis * $policy->jkk_rate);
            $jkm = round($basis * $policy->jkm_rate);
            $employer = $employerHealth + $jkk + $jkm + round($basis * $policy->jht_employer_rate) + round(min($basis, $policy->pension_cap) * $policy->jp_employer_rate);
            $taxableGross = $gross + $employerHealth + $jkk + $jkm;
            $previousItem = PayrollItem::where('employee_id', $e->id)->whereHas('period', fn ($q) => $q->where('month', '>=', $start->format('Y').'-01')->where('month', '<', $p->month)->whereNotNull('published_at'))->oldest('id')->first();
            $taxStatus = $previousItem?->breakdown['tax_status'] ?? $e->tax_status;
            $category = match ($taxStatus) {
                'TK/0','TK/1','K/0' => 'A','K/3' => 'C',default => 'B'
            };
            $last = $start->month === 12 || ($e->ended_at && $e->ended_at->format('Y-m') === $p->month);
            $annual = null;
            if ($last) {
                $prior = PayrollItem::where('employee_id', $e->id)->whereHas('period', fn ($q) => $q->where('month', '>=', $start->format('Y').'-01')->where('month', '<', $p->month)->whereNotNull('published_at'))->get();
                $firstMonth = max($e->joined_at->format('Y-m'), $start->format('Y').'-01');
                $expected = (int) Carbon::parse($firstMonth.'-01')->diffInMonths($start);
                if ($prior->count() !== $expected) {
                    $this->fail('Rekonsiliasi '.$e->name.' membutuhkan payroll terbit setiap bulan sejak '.$firstMonth.'. Lengkapi riwayat tahun berjalan.');
                }
                $yearGross = $taxableGross + $prior->sum(fn ($i) => $i->breakdown['taxable_gross']);
                $yearPension = $jht + $jp + $prior->sum(fn ($i) => $i->breakdown['jht'] + $i->breakdown['jp']);
                $cost = min($yearGross * $policy->job_cost_rate, $policy->job_cost_cap * ($prior->count() + 1));
                [$marital,$dependents] = explode('/', $taxStatus);
                $ptkp = $policy->ptkp_base + $policy->ptkp_dependent * ((int) $dependents + ($marital === 'K' ? 1 : 0));
                $pkp = floor(max(0, $yearGross - $cost - $yearPension - $ptkp) / 1000) * 1000;
                $annual = 0;
                $previous = 0;
                foreach (json_decode($policy->annual_brackets, true) as [$cap,$rate]) {
                    $annual += max(0, min($pkp, $cap) - $previous) * $rate;
                    $previous = $cap;
                }
                $tax = round($annual - $prior->sum('tax'));
            } else {
                $tax = null;
                foreach (json_decode($policy->ter_brackets, true)[$category] as [$cap,$rate]) {
                    if ($taxableGross <= $cap) {
                        $tax = round($taxableGross * $rate);
                        break;
                    }
                }
                if ($tax === null) {
                    $this->fail('Tabel TER tidak mencakup penghasilan '.$e->name.'.');
                }
            }
            $absenceCut = round($late * $policy->late_penalty + $absent * $policy->absence_penalty);
            $deductions = $health + $jht + $jp + $tax + $other + $absenceCut;
            $net = $gross - $deductions;
            if ($net < 0) {
                $this->fail('Gaji bersih '.$e->name.' negatif. Periksa potongan.');
            }
            PayrollItem::create(['payroll_period_id' => $p->id, 'employee_id' => $e->id, 'gross' => $gross, 'deductions' => $deductions, 'tax' => $tax, 'net' => $net, 'employer_contributions' => $employer, 'breakdown' => [
                'name' => $e->name, 'number' => $e->employee_number, 'department' => $e->department->name, 'position' => $e->position->name, 'bank' => $e->bank_name, 'account' => $e->bank_account, 'holder' => $e->bank_holder, 'tax_status' => $taxStatus, 'category' => $category, 'tax_method' => $last ? 'Rekonsiliasi tahunan Pasal 17' : 'TER bulanan', 'annual_tax' => $annual,
                'basic_salary' => $base, 'fixed_allowance' => $fixed, 'meal_allowance' => $meal, 'transport_allowance' => $transport, 'proration' => $factor, 'regular' => $regular, 'overtime' => $overtime, 'overtime_hours' => $hours, 'bonus' => $bonus, 'thr' => $thr, 'health' => $health, 'jht' => $jht, 'jp' => $jp, 'other' => $other, 'attendance_cut' => $absenceCut, 'late_minutes' => $late, 'absent' => $absent, 'taxable_gross' => $taxableGross, 'employer_health' => $employerHealth, 'employer_jht' => round($basis * $policy->jht_employer_rate), 'employer_jp' => round(min($basis,$policy->pension_cap) * $policy->jp_employer_rate), 'jkk' => $jkk, 'jkm' => $jkm,
            ]]);
        }
        $p->update(['generated_at' => now(), 'policy_snapshot' => (array) $policy]);
        Activity::log('Menghitung payroll','payroll',$p->id);
        Activity::notify(['spv_hrd'], 'Hasil payroll '.$p->month.' siap direview', '/payroll/'.$p->id);
    }
}
