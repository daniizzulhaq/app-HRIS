<?php

// Integration checks run inside a rolled-back transaction; operational data stays intact.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PerformanceController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\ReportController;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Services\PayrollService;
use App\Services\PerformanceService;
use App\Support\Access;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$checks = 0;
function check($condition, $name) {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: '.$name); }
    $checks++;
    echo "PASS: $name\n";
}
function req(array $data = [], string $method = 'POST', string $url = '/') {
    $r = Request::create($url, $method, $data);
    $r->setLaravelSession(app('session')->driver());
    app()->instance('request', $r);
    return $r;
}
function denied(callable $fn, $name) {
    try { $fn(); } catch (Symfony\Component\HttpKernel\Exception\HttpException|Illuminate\Validation\ValidationException $e) {
        check(true, $name);
        return;
    }
    throw new RuntimeException('FAIL: '.$name.' unexpectedly allowed');
}
DB::beginTransaction();
try {
    $stamp = ['created_at' => now(), 'updated_at' => now()];
    if (! DB::table('payroll_policies')->exists()) {
        DB::table('payroll_policies')->insert((require __DIR__.'/fixtures/payroll-policy.php') + [
            'name' => 'Integration request policy', 'effective_from' => '2026-01-01', 'effective_until' => '2026-12-31', 'verified' => true,
        ] + $stamp);
    }
    $payroll = User::where('role', 'hrd_payroll')->firstOrFail();
    // Manager is a test fixture; the clean six-account seed intentionally has none.
    $manager = User::where('role', 'manager')->first();
    if (! $manager) {
        $managerEmployee = Employee::firstOrFail()->replicate();
        $managerEmployee->fill(['name' => 'Integration Manager', 'employee_number' => 'TEST-MGR-'.uniqid(), 'email' => uniqid().'@integration.test', 'nik' => null, 'joined_at' => '2026-12-01', 'ended_at' => null, 'manager_id' => User::where('role', 'owner')->value('employee_id'), 'status' => 'Aktif'])->save();
        $manager = User::create(['name' => $managerEmployee->name, 'email' => $managerEmployee->email, 'password' => 'Integration!2026', 'role' => 'manager', 'employee_id' => $managerEmployee->id]);
    }
    $spv = User::where('role', 'spv_hrd')->firstOrFail();
    $legal = User::where('role', 'hrd_legal')->firstOrFail();
    $owner = User::where('role', 'owner')->firstOrFail();
    $employee = Employee::firstOrFail()->replicate();
    $employee->fill(['name' => 'Integration Employee', 'employee_number' => 'TEST-'.uniqid(), 'email' => uniqid().'@integration.test', 'nik' => null, 'joined_at' => '2024-11-01', 'ended_at' => null, 'manager_id' => $manager->employee_id, 'leave_quota' => 12, 'status' => 'Aktif'])->save();
    $user = User::create(['name' => $employee->name, 'email' => $employee->email, 'password' => 'Integration!2026', 'role' => 'employee', 'employee_id' => $employee->id]);
    DB::table('compensations')->insert(['employee_id' => $employee->id, 'basic_salary' => 6000000, 'fixed_allowance' => 500000, 'meal_allowance' => 450000, 'transport_allowance' => 350000] + $stamp);

    Auth::login($legal);
    check(Access::can('recruitment', true) && Access::can('legal', true), 'Legal manages recruitment and legal reports');
    Auth::login($payroll);
    check(!Access::can('recruitment') && Access::can('payroll', true), 'Payroll has salary processing, no recruitment');
    Auth::login($user);
    check(!Access::can('documents') && !Access::can('payroll') && Access::can('performance') && !Access::can('performance', true), 'Employee limited to own attendance, leave and read-only KPI');

    $requests = app(RequestController::class);
    $salary = app(PayrollService::class);
    $requests->store(req(['type' => 'Cuti', 'start_date' => '2026-12-07', 'end_date' => '2026-12-08', 'reason' => 'Integration test']), $salary);
    $leave = DB::table('leave_requests')->where('employee_id', $employee->id)->latest('id')->first();
    check($leave->status === 'Menunggu atasan' && (int)$leave->approver_employee_id === (int)$manager->employee_id, 'Leave routed to designated direct leader');
    Auth::login($payroll);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Invalid payroll approval']), $leave->id, $salary), 'Payroll cannot approve leave');
    Auth::login($spv);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Cannot bypass leader']), $leave->id, $salary), 'HRD cannot bypass leader stage');
    Auth::login($manager);
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Leader approved']), $leave->id, $salary);
    check(DB::table('leave_requests')->find($leave->id)->status === 'Menunggu verifikasi HRD' && !DB::table('attendances')->where('employee_id', $employee->id)->exists(), 'Leader approval goes to SPV HRD without final attendance');
    Auth::login($payroll);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Too early', 'category' => 'Cuti Tahunan']), $leave->id, $salary), 'HRD Payroll cannot verify before SPV HRD and Direktur');
    Auth::login($spv);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'No category']), $leave->id, $salary), 'SPV HRD must choose a review category');
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Quota and documents checked', 'category' => 'Cuti Tahunan']), $leave->id, $salary);
    $hrdLeave = DB::table('leave_requests')->find($leave->id);
    check($hrdLeave->status === 'Menunggu persetujuan manajemen' && (int)$hrdLeave->management_employee_id === (int)$owner->employee_id && $hrdLeave->category === 'Cuti Tahunan' && !DB::table('attendances')->where('employee_id', $employee->id)->exists(), 'SPV HRD forwards to Direktur with category');
    Auth::login($manager);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Manager is not management']), $leave->id, $salary), 'Manager cannot give management approval');
    Auth::login($owner);
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Direktur approved']), $leave->id, $salary);
    check(DB::table('leave_requests')->find($leave->id)->status === 'Menunggu verifikasi personalia' && !DB::table('attendances')->where('employee_id', $employee->id)->exists(), 'Direktur approval waits for HRD Payroll verification');
    Auth::login($payroll);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'No category']), $leave->id, $salary), 'HRD Payroll must confirm the category');
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Verified', 'category' => 'Cuti Tahunan']), $leave->id, $salary);
    $finalLeave = DB::table('leave_requests')->find($leave->id);
    check($finalLeave->status === 'Terverifikasi' && $finalLeave->leader_by && $finalLeave->reviewed_by && $finalLeave->management_by && $finalLeave->personnel_by === $payroll->id && $finalLeave->category === 'Cuti Tahunan' && DB::table('attendances')->where('employee_id', $employee->id)->where('status', 'Cuti')->count() === 2, 'HRD Payroll verification records two leave days and all reviewers');
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Duplicate']), $leave->id, $salary), 'Repeated approval rejected');

    // Leader sebagai atasan langsung: Karyawan → Leader → SPV HRD → Direktur.
    $leaderEmployee = Employee::firstOrFail()->replicate();
    $leaderEmployee->fill(['name' => 'Integration Leader', 'employee_number' => 'TEST-'.uniqid(), 'email' => uniqid().'@integration.test', 'nik' => null, 'joined_at' => '2026-12-01', 'ended_at' => null, 'manager_id' => $manager->employee_id, 'leave_quota' => 12, 'status' => 'Aktif'])->save();
    $leaderUser = User::create(['name' => $leaderEmployee->name, 'email' => $leaderEmployee->email, 'password' => 'Integration!2026', 'role' => 'leader', 'employee_id' => $leaderEmployee->id]);
    $member = Employee::firstOrFail()->replicate();
    $member->fill(['name' => 'Integration Member', 'employee_number' => 'TEST-'.uniqid(), 'email' => uniqid().'@integration.test', 'nik' => null, 'joined_at' => '2026-12-01', 'ended_at' => null, 'manager_id' => $leaderEmployee->id, 'leave_quota' => 1, 'status' => 'Aktif'])->save();
    $memberUser = User::create(['name' => $member->name, 'email' => $member->email, 'password' => 'Integration!2026', 'role' => 'employee', 'employee_id' => $member->id]);
    Auth::login($leaderUser);
    check(Access::employees()->whereKey($member->id)->exists() && !Access::employees()->whereKey($employee->id)->exists(), 'Leader sees own team only');
    Auth::login($manager);
    check(Access::employees()->whereKey($member->id)->exists(), 'Manager sees indirect subordinates through leader');
    // Jenjang: Leader → SPV HRD (yang sekaligus memverifikasi) → Direktur. Leader baru bekerja: belum ada hak cuti tahunan.
    Auth::login($leaderUser);
    $requests->store(req(['type' => 'Cuti', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'reason' => 'Leader leave']), $salary);
    $leaderLeave = DB::table('leave_requests')->where('employee_id', $leaderEmployee->id)->latest('id')->first();
    check((int)$leaderLeave->approver_employee_id === (int)$spv->employee_id, 'Leader leave goes to SPV HRD, not the Manager in the chain');
    Auth::login($spv);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Not eligible yet', 'category' => 'Cuti Tahunan']), $leaderLeave->id, $salary), 'Annual leave blocked before one year of service');
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Approved', 'category' => 'Potong Gaji']), $leaderLeave->id, $salary);
    $leaderLeave = DB::table('leave_requests')->find($leaderLeave->id);
    check($leaderLeave->status === 'Menunggu persetujuan manajemen' && $leaderLeave->reviewed_by && $leaderLeave->category === 'Potong Gaji', 'SPV HRD as superior counts once, then Direktur');
    Auth::login($owner);
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Direktur ok']), $leaderLeave->id, $salary);
    check(DB::table('leave_requests')->find($leaderLeave->id)->status === 'Menunggu verifikasi personalia', 'Direktur approval goes to HRD Payroll verification');
    Auth::login($payroll);
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Verified', 'category' => 'Potong Gaji']), $leaderLeave->id, $salary);
    check(DB::table('leave_requests')->find($leaderLeave->id)->status === 'Terverifikasi', 'Leader leave finalised by HRD Payroll');
    check($requests->balance(Employee::find($employee->id), 2026)['used'] === 2 && $requests->balance(Employee::find($employee->id), 2026)['left'] === 10, 'Employee balance shows used and remaining days');
    Auth::login($memberUser);
    $requests->store(req(['type' => 'Cuti', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15', 'reason' => 'Over quota leave']), $salary);
    $unpaid = DB::table('leave_requests')->where('employee_id', $member->id)->latest('id')->first();
    check($unpaid->status === 'Menunggu atasan' && (int)$unpaid->approver_employee_id === (int)$leaderEmployee->id, 'Member leave routed to own leader');
    Auth::login($manager);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Not the leader']), $unpaid->id, $salary), 'Manager cannot skip the leader stage');
    Auth::login($leaderUser);
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Leader ok']), $unpaid->id, $salary);
    check(DB::table('leave_requests')->find($unpaid->id)->status === 'Menunggu verifikasi HRD', 'Leader approval goes to SPV HRD');
    Auth::login($spv);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Over quota', 'category' => 'Cuti Tahunan']), $unpaid->id, $salary), 'Annual leave category blocked when quota is insufficient');
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Unpaid leave', 'category' => 'Potong Gaji']), $unpaid->id, $salary);
    Auth::login($owner);
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Direktur ok']), $unpaid->id, $salary);
    Auth::login($payroll);
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Unpaid leave verified', 'category' => 'Potong Gaji']), $unpaid->id, $salary);
    check(DB::table('leave_requests')->find($unpaid->id)->status === 'Terverifikasi' && DB::table('attendances')->where('employee_id', $member->id)->where('status', 'Izin')->where('notes', 'like', '%Potong Gaji%')->count() === 2, 'Potong Gaji leave recorded after HRD Payroll verification');

    // Leader sakit: SPV HRD (jenjang di atas Leader) menyetujui sekaligus memverifikasi → Direktur.
    Auth::login($leaderUser);
    $requests->store(req(['type' => 'Sakit', 'start_date' => '2026-12-16', 'end_date' => '2026-12-16', 'reason' => 'Leader sick']), $salary);
    $leaderLeave = DB::table('leave_requests')->where('employee_id', $leaderEmployee->id)->latest('id')->first();
    check((int)$leaderLeave->approver_employee_id === (int)$spv->employee_id, 'Leader sick leave routed to SPV HRD');
    Auth::login($manager);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Manager skips']), $leaderLeave->id, $salary), 'Manager cannot approve a leader request');
    Auth::login($spv);
    denied(fn () => $requests->review(req(['status' => 'Disetujui', 'review_note' => 'No category']), $leaderLeave->id, $salary), 'SPV HRD as superior must choose a category');
    $requests->review(req(['status' => 'Disetujui', 'review_note' => 'Doctor note ok', 'category' => 'Sakit']), $leaderLeave->id, $salary);
    check(DB::table('leave_requests')->find($leaderLeave->id)->status === 'Menunggu persetujuan manajemen', 'Leader leave waits for Direktur');
    Auth::login($owner);
    $requests->review(req(['status' => 'Ditolak', 'review_note' => 'Direktur rejects']), $leaderLeave->id, $salary);
    check(DB::table('leave_requests')->find($leaderLeave->id)->status === 'Ditolak' && !DB::table('attendances')->where('employee_id', $leaderEmployee->id)->where('date', '2026-12-16')->exists(), 'Direktur rejection records nothing');

    // SPV HRD cuti → Manager; Manager cuti → Direktur.
    Auth::login($spv);
    $requests->store(req(['type' => 'Cuti', 'start_date' => '2026-12-28', 'end_date' => '2026-12-28', 'reason' => 'SPV leave']), $salary);
    check((int)DB::table('leave_requests')->where('employee_id', $spv->employee_id)->latest('id')->value('approver_employee_id') === (int)$manager->employee_id, 'SPV HRD leave routed to Manager');
    Auth::login($manager);
    $requests->store(req(['type' => 'Cuti', 'start_date' => '2026-12-29', 'end_date' => '2026-12-29', 'reason' => 'Manager leave']), $salary);
    check((int)DB::table('leave_requests')->where('employee_id', $manager->employee_id)->latest('id')->value('approver_employee_id') === (int)$owner->employee_id, 'Manager leave routed to Direktur');
    Auth::login($payroll);
    denied(fn () => app(AttendanceController::class)->store(req(['employee_id' => $employee->id, 'date' => '2026-12-01', 'status' => 'Cuti', 'notes' => 'Unverified leave']), $salary), 'Manual leave attendance requires verified request');

    Auth::login($user);
    $requests->store(req(['type'=>'Cuti','start_date'=>'2026-12-09','end_date'=>'2026-12-09','reason'=>'Cancellation test']),$salary);
    $cancelled = DB::table('leave_requests')->where('employee_id',$employee->id)->latest('id')->first();
    $requests->cancel($cancelled->id,$salary);
    check(DB::table('leave_requests')->find($cancelled->id)->status==='Dibatalkan','Employee may cancel pending leave');
    $requests->store(req(['type'=>'Cuti','start_date'=>'2026-12-10','end_date'=>'2026-12-10','reason'=>'Rejection test']),$salary);
    $rejected = DB::table('leave_requests')->where('employee_id',$employee->id)->latest('id')->first();
    Auth::login($manager);
    $requests->review(req(['status'=>'Ditolak','review_note'=>'Operational needs']),$rejected->id,$salary);
    check(DB::table('leave_requests')->find($rejected->id)->status==='Ditolak'&&!DB::table('attendances')->where('employee_id',$employee->id)->where('date','2026-12-10')->exists(),'Leader rejection creates no leave attendance');

    Auth::login($legal);
    $moduleController = app(ModuleController::class);
    $legalData = ['title'=>'Integration legality','type'=>'Perizinan perusahaan','issuer'=>'Example issuer','deadline'=>'2026-12-15','responsible'=>'Legal officer','status'=>'Diproses','activity'=>'Document renewal','obstacles'=>'Awaiting data','follow_up'=>'Confirm supporting documents'];
    $moduleController->store(req($legalData),'legal');
    check(DB::table('legal_reports')->where('title','Integration legality')->where('follow_up','Confirm supporting documents')->exists(),'Legal can save management progress, responsibility and follow-up');
    denied(fn () => $moduleController->store(req(array_replace($legalData,['status'=>'Selesai'])),'legal'),'Completed legality report requires supporting document');
    $reportController = app(ReportController::class);
    $report = $reportController->index(req(['type'=>'legal','from'=>'2026-12-01','to'=>'2026-12-31'],'GET'));
    check($report->getData()['rows']->count()>0,'Legal report includes the newly saved record');
    $legalPdf = $reportController->export(req(['type'=>'legal','from'=>'2026-12-01','to'=>'2026-12-31'],'GET'),'pdf');
    check(str_starts_with($legalPdf->getContent(),'%PDF'),'Legality report exports valid PDF');
    $legalExcel = $reportController->export(req(['type'=>'legal','from'=>'2026-12-01','to'=>'2026-12-31'],'GET'),'xlsx');
    ob_start(); $legalExcel->sendContent(); $excelContent=ob_get_clean();
    check(str_starts_with($excelContent,'PK'),'Legality report exports valid Excel package');
    Auth::login($payroll);
    denied(fn () => $moduleController->index(req([],'GET'),'legal'),'Payroll cannot read legal management records');
    denied(fn () => $moduleController->store(req(['title'=>'Unauthorized']),'vacancies'),'Payroll cannot write recruitment through direct controller access');

    $performance = app(PerformanceController::class);
    $scoring = app(PerformanceService::class);
    check($scoring->score('higher', 100, 90) === 90 && $scoring->score('higher', 100, 150) === 100, 'Higher-is-better formula and cap');
    check($scoring->score('lower', 5, 10) === 50 && $scoring->score('lower', 5, 0) === 100 && $scoring->score('lower', 0, 0) === 100 && $scoring->score('lower', 0, 1) === 0, 'Lower-is-better and zero target cases');
    Auth::login($manager);
    $period = now()->format('Y-m');
    denied(fn () => $performance->initialize(req(['employee_id' => $employee->id, 'period' => $period]), $scoring), 'Missing/invalid indicator weight total blocks KPI setup');
    $indicatorIds = [];
    foreach ([50,30,20] as $i => $weight) {
        $indicatorIds[] = DB::table('kpi_indicators')->insertGetId(['position_id' => $employee->position_id, 'name' => 'Integration indicator '.$i, 'unit' => '%', 'direction' => 'higher', 'target' => 100, 'weight' => $weight, 'evidence_rule' => 'Verified output report', 'status' => 'Aktif'] + $stamp);
    }
    $performance->initialize(req(['employee_id' => $employee->id, 'period' => $period]), $scoring);
    $kpiRows = $scoring->rows($employee->id, $period)->get();
    DB::table('kpi_indicators')->where('id', $indicatorIds[0])->update(['target' => 999]);
    check((float)DB::table('performance_reviews')->find($kpiRows[0]->id)->target === 100.0, 'Period targets are snapshots of master indicators');
    denied(fn () => $performance->action(req(['employee_id' => $employee->id, 'period' => $period, 'action' => 'submit']), $scoring), 'KPI submission requires evidence for every indicator');
    foreach ([90,80,100] as $i => $actual) {
        $performance->update(req(['actual' => $actual, 'evidence' => 'Output report '.$i, 'score' => 1]), $kpiRows[$i]->id, $scoring);
    }
    $total = $scoring->rows($employee->id, $period)->get()->sum(fn($r) => $r->score*$r->weight/100);
    check(abs($total-89)<0.001, 'Weighted KPI final value is 89; manual score input ignored');
    $performance->action(req(['employee_id' => $employee->id, 'period' => $period, 'action' => 'submit']), $scoring);
    denied(fn () => $performance->update(req(['actual' => 99, 'evidence' => 'Blocked']), $kpiRows[0]->id, $scoring), 'Submitted KPI cannot be edited');
    Auth::login($spv);
    $performance->action(req(['employee_id' => $employee->id, 'period' => $period, 'action' => 'return', 'note' => 'Add confirmation']), $scoring);
    check($scoring->rows($employee->id, $period)->first()->status === 'Draft', 'HRD can return KPI for revision');
    Auth::login($manager);
    $performance->action(req(['employee_id' => $employee->id, 'period' => $period, 'action' => 'submit']), $scoring);
    Auth::login($spv);
    $performance->action(req(['employee_id' => $employee->id, 'period' => $period, 'action' => 'verify', 'note' => 'Evidence checked']), $scoring);
    check($scoring->rows($employee->id, $period)->get()->every(fn($r)=>$r->status==='Terverifikasi' && $r->verified_by), 'HRD verifies and locks all indicators');
    Auth::login($user);
    denied(fn () => $performance->index(req(['employee_id' => $manager->employee_id], 'GET')), 'Employee cannot read another employee KPI');

    $policy = (array) DB::table('payroll_policies')->first();
    unset($policy['id']);
    $policy['name'] = 'Integration policy';
    $policy['effective_from'] = '2024-01-01'; $policy['effective_until'] = '2024-12-31';
    $policy['verified'] = true; $policy['late_penalty'] = 100; $policy['absence_penalty'] = 100000;
    DB::table('payroll_policies')->insert($policy);
    $p = PayrollPeriod::firstOrCreate(['month' => '2024-11']);
    $controller = app(PayrollController::class);
    Auth::login($payroll);
    denied(fn () => $controller->action(req(['action' => 'validate']), $p, $salary), 'Payroll cannot validate own input recap');
    Auth::login($spv);
    denied(fn () => $controller->action(req(['action' => 'validate']), $p, $salary), 'Missing attendance blocks payroll validation');
    foreach (Carbon::parse('2024-11-01')->daysUntil('2024-12-01') as $day) {
        if ($day->isWeekend()) { continue; }
        DB::table('attendances')->insert(['employee_id' => $employee->id, 'date' => $day->toDateString(), 'status' => 'Hadir', 'clock_in' => $day->copy()->setTime(8,0), 'clock_out' => $day->copy()->setTime(17,0), 'late_minutes' => 0] + $stamp);
    }
    $recap = $salary->recap('2024-11')->firstWhere('id', $employee->id);
    check($recap->present === 21 && $recap->missing === 0, 'Payroll automatically aggregates the selected month');
    $controller->action(req(['action' => 'validate']), $p, $salary);
    check($p->fresh()->attendance_validated_at !== null, 'HRD validation persists even when last day is a weekend');
    Auth::login($payroll);
    $controller->action(req(['action' => 'generate']), $p, $salary);
    $item = $p->items()->firstOrFail();
    check((float)$item->gross === 7300000.0 && $item->net > 0 && $p->fresh()->generated_at, 'Payroll calculates routine salary and net amount');
    check($p->fresh()->attendance_validated_at !== null, 'Generate recheck does not mutate validation state');
    $netBeforeSp = (float)$item->net;
    $spLetterId = DB::table('disciplinary_letters')->insertGetId([
        'employee_id'=>$employee->id, 'number'=>'TEST-NET-SP-'.uniqid(), 'type'=>'Surat peringatan 1', 'date'=>'2024-11-15',
        'subject'=>'Integration payroll deduction', 'body'=>'Test SP', 'signer'=>'Test Legal', 'status'=>'Diterbitkan',
        'deduction_amount'=>150000, 'payroll_month'=>'2024-11',
    ] + $stamp);
    app(\App\Services\WarningLetterService::class)->sync(\App\Models\Record::at('disciplinary_letters')->findOrFail($spLetterId));
    check($p->fresh()->generated_at === null, 'SP invalidates a generated draft so payroll must be recalculated');
    $controller->action(req(['action'=>'generate']), $p, $salary);
    $item = $p->items()->where('employee_id',$employee->id)->firstOrFail();
    check(abs($netBeforeSp - (float)$item->net - 150000) < 0.001, 'SP deduction reduces recalculated employee net salary by the configured amount');
    Auth::login($spv);
    denied(fn () => $controller->action(req(['action' => 'generate']), $p, $salary), 'Supervisor cannot bypass Payroll calculation responsibility');
    $controller->action(req(['action' => 'review']), $p, $salary);
    Auth::login($owner);
    $controller->action(req(['action' => 'approve']), $p, $salary);
    Auth::login($payroll);
    denied(fn () => $controller->action(req(['action' => 'generate']), $p, $salary), 'Approved payroll cannot be recalculated');
    $controller->action(req(['action' => 'pay', 'payment_reference' => 'INTEGRATION-TRANSFER']), $p, $salary);
    $controller->action(req(['action' => 'publish']), $p, $salary);
    check($p->fresh()->published_at && $p->fresh()->paid_at, 'Payroll completes payment and slip publication');
    $pdf = $controller->slip($item);
    check(str_starts_with($pdf->getContent(), '%PDF'), 'Published payroll slip produces a valid PDF');

    foreach ([$user,$manager,$payroll,$spv,$legal,$owner] as $actor) {
        Auth::login($actor);
        req([], 'GET');
        foreach (['/requests', '/attendance', '/data/performance', '/data/legal', '/data/vacancies'] as $url) {
            $area = ['/attendance'=>'attendance','/data/performance'=>'performance','/data/legal'=>'legal','/data/vacancies'=>'recruitment'][$url] ?? null;
            if ($area && !Access::can($area)) { continue; }
            $view = match ($url) {
                '/requests' => $requests->index(req([], 'GET')),
                '/attendance' => app(AttendanceController::class)->index(req([], 'GET')),
                '/data/performance' => $performance->index(req(['employee_id'=>$employee->id,'period'=>$period], 'GET')),
                default => app(ModuleController::class)->index(req([], 'GET'), $url==='/data/legal'?'legal':'vacancies'),
            };
            check(strlen($view->render())>500, $actor->role.' renders '.$url);
        }
        if (Access::can('payroll')) { check(strlen($controller->show($p->fresh(),$salary)->render())>500, $actor->role.' renders payroll details'); }
    }
    echo "SUCCESS: $checks integration checks passed. All fixture data rolled back.\n";
} finally {
    DB::rollBack();
}
