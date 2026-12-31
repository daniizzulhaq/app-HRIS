<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\AttendanceController;
use App\Models\Employee;
use App\Models\User;
use App\Services\AttendanceVerification as AV;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Seluruh data uji memakai database SQLite terpisah dalam memori.
config([
    'database.default' => 'attendance_test',
    'database.connections.attendance_test' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:', 'url' => null]),
    'session.driver' => 'array',
    'hashing.bcrypt.rounds' => 4,
]);
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++; echo 'PASS: '.$message.PHP_EOL;
}
function req(array $data = [], array $files = []): Request {
    $r = Request::create('/attendance/clock', 'POST', $data, [], $files);
    $r->setLaravelSession(app('session')->driver()); app()->instance('request', $r); return $r;
}
function denied(callable $fn, string $name): void {
    try { $fn(); } catch (Symfony\Component\HttpKernel\Exception\HttpException|Illuminate\Validation\ValidationException $e) { check(true, $name); return; }
    throw new RuntimeException('FAIL: '.$name);
}

$photos = [];
DB::beginTransaction();
try {
    Carbon::setTestNow(Carbon::parse('2031-03-04 08:05:00'));
    $controller = app(AttendanceController::class);
    $service = app(PayrollService::class);
    $office = ['lat' => -6.5971470, 'lng' => 106.8060380];
    DB::table('attendance_locations')->update(['status' => 'Nonaktif']);
    DB::table('attendance_locations')->insert(['name' => 'Kantor Test', 'latitude' => $office['lat'], 'longitude' => $office['lng'], 'radius' => 100, 'status' => 'Aktif', 'created_at' => now(), 'updated_at' => now()]);

    check(AV::distance($office['lat'], $office['lng'], $office['lat'] + 0.0009, $office['lng']) === 100, 'Distance of 0.0009° latitude is about 100 m');

    $stamp = ['created_at' => now(), 'updated_at' => now()];
    $department = DB::table('departments')->insertGetId(['name' => 'Test', 'code' => 'TEST'] + $stamp);
    $position = DB::table('positions')->insertGetId(['name' => 'Test', 'department_id' => $department] + $stamp);
    $shift = DB::table('shifts')->insertGetId(['name' => 'Regular', 'start_time' => '08:00', 'end_time' => '17:00', 'grace_minutes' => 10] + $stamp);
    $actor = function (string $role, ?int $managerId = null) use ($department, $position, $shift): User {
        $id = uniqid();
        $employee = Employee::create(['name' => 'Absen '.$role, 'employee_number' => 'TEST-'.$id, 'email' => $id.'@absen.test',
            'department_id' => $department, 'position_id' => $position, 'shift_id' => $shift,
            'joined_at' => '2030-01-01', 'status' => 'Aktif', 'manager_id' => $managerId]);

        return User::create(['name' => $employee->name, 'email' => $employee->email, 'password' => 'Integration!2026', 'role' => $role, 'employee_id' => $employee->id]);
    };
    $director = $actor('owner');
    $spv = $actor('spv_hrd', $director->employee_id);
    $payroll = $actor('hrd_payroll', $spv->employee_id);
    $legal = $actor('hrd_legal', $spv->employee_id);
    $manager = $actor('manager', $director->employee_id);

    // Jalankan migrasi pada antrean lama, termasuk keputusan yang sudah tercatat.
    $migration = require __DIR__.'/../database/migrations/2026_12_31_000001_route_staff_attendance_to_spv.php';
    $migration->down();
    $legacy = function (User $applicant, string $date, string $verification, ?int $leaderBy = null) use ($stamp, $spv): int {
        return DB::table('attendances')->insertGetId([
            'employee_id' => $applicant->employee_id, 'date' => $date, 'status' => 'Hadir',
            'clock_in' => $date.' 08:00:00', 'clock_out' => $date.' 17:00:00',
            'verification' => $verification, 'approver_employee_id' => $spv->employee_id,
            'leader_by' => $leaderBy, 'leader_at' => $leaderBy ? $date.' 18:00:00' : null,
        ] + $stamp);
    };
    $legacyLegal = $legacy($legal, '2031-02-03', AV::LEADER);
    $legacyPayroll = $legacy($payroll, '2031-02-03', AV::PAYROLL, $spv->id);
    $legacySpv = $legacy($spv, '2031-02-03', AV::LEADER);
    $legacyFinal = $legacy($legal, '2031-02-04', AV::VERIFIED, $spv->id);
    $legacyRejected = $legacy($legal, '2031-02-05', AV::REJECTED);
    $finalBefore = (array)DB::table('attendances')->find($legacyFinal);
    $rejectedBefore = (array)DB::table('attendances')->find($legacyRejected);
    $migration->up();
    check(DB::table('attendances')->find($legacyLegal)->verification === AV::SPV, 'Migration sends pending Legal attendance directly to SPV');
    $oldPayroll = DB::table('attendances')->find($legacyPayroll);
    check($oldPayroll->verification === AV::SPV && !$oldPayroll->approver_employee_id && (int)$oldPayroll->leader_by === (int)$spv->id, 'Migration preserves earlier approvals while rerouting Payroll attendance');
    Auth::login($spv);
    check(AV::stage($oldPayroll) === 'spv' && AV::queue()->pluck('attendances.id')->contains($oldPayroll->id), 'Migrated attendance remains actionable for SPV');
    $oldSpv = DB::table('attendances')->find($legacySpv);
    check($oldSpv->verification === AV::DIRECTOR && (int)$oldSpv->approver_employee_id === (int)$director->employee_id, 'Migration sends pending SPV attendance to the director');
    check((array)DB::table('attendances')->find($legacyFinal) === $finalBefore + ['director_by' => null, 'director_at' => null], 'Migration preserves completed attendance');
    check((array)DB::table('attendances')->find($legacyRejected) === $rejectedBefore + ['director_by' => null, 'director_at' => null], 'Migration preserves rejected attendance');
    $leader = Employee::firstOrFail()->replicate();
    $leader->fill(['name' => 'Absen Leader', 'employee_number' => 'TEST-'.uniqid(), 'email' => uniqid().'@absen.test', 'nik' => null, 'joined_at' => '2030-01-01', 'ended_at' => null, 'manager_id' => $spv->employee_id, 'status' => 'Aktif'])->save();
    $leaderUser = User::create(['name' => $leader->name, 'email' => $leader->email, 'password' => 'Integration!2026', 'role' => 'leader', 'employee_id' => $leader->id]);
    $staff = Employee::firstOrFail()->replicate();
    $staff->fill(['name' => 'Absen Staff', 'employee_number' => 'TEST-'.uniqid(), 'email' => uniqid().'@absen.test', 'nik' => null, 'joined_at' => '2030-01-01', 'ended_at' => null, 'manager_id' => $leader->id, 'status' => 'Aktif'])->save();
    $staffUser = User::create(['name' => $staff->name, 'email' => $staff->email, 'password' => 'Integration!2026', 'role' => 'employee', 'employee_id' => $staff->id]);

    $clock = function (string $action, float $lat, float $lng, bool $photo = true) use ($controller, $service) {
        return $controller->clock(req(['action' => $action, 'latitude' => $lat, 'longitude' => $lng, 'accuracy' => 12], $photo ? ['photo' => UploadedFile::fake()->image('selfie.jpg', 480, 640)] : []), $service);
    };

    Auth::login($staffUser);
    denied(fn () => $clock('in', $office['lat'], $office['lng'], false), 'Clock-in without a photo is rejected');
    $response = $clock('in', $office['lat'] + 0.01, $office['lng']);
    check($response->getSession()->get('errors')?->has('location') && !DB::table('attendances')->where('employee_id', $staff->id)->exists(), 'Clock-in outside the office area is rejected automatically');
    $clock('in', $office['lat'] + 0.0003, $office['lng']);
    $row = DB::table('attendances')->where('employee_id', $staff->id)->first();
    $photos[] = $row->photo_in;
    check($row->status === 'Hadir' && $row->verification === AV::LEADER && (int)$row->approver_employee_id === (int)$leader->id && $row->distance_in <= 40 && Storage::disk('local')->exists($row->photo_in), 'Clock-in inside the area stores photo, distance and goes to the leader');

    Auth::login($leaderUser);
    denied(fn () => $controller->review(req(['ids' => [$row->id], 'decision' => 'approve']), $service), 'Leader cannot approve before clock-out');
    Auth::login($staffUser);
    Carbon::setTestNow(Carbon::parse('2031-03-04 17:02:00'));
    $clock('out', $office['lat'], $office['lng'] + 0.0002);
    $row = DB::table('attendances')->find($row->id);
    $photos[] = $row->photo_out;
    check($row->clock_out && $row->photo_out && $row->distance_out !== null, 'Clock-out also needs photo and location');

    Auth::login($payroll);
    denied(fn () => $controller->review(req(['ids' => [$row->id], 'decision' => 'approve']), $service), 'HRD Payroll cannot skip the leader');
    Auth::login($leaderUser);
    check(AV::queue()->pluck('attendances.id')->contains($row->id), 'Leader sees the attendance in the approval queue');
    $controller->review(req(['ids' => [$row->id], 'decision' => 'approve']), $service);
    check(DB::table('attendances')->find($row->id)->verification === AV::PAYROLL, 'Leader approval goes to HRD Payroll');
    Auth::login($spv);
    denied(fn () => $controller->review(req(['ids' => [$row->id], 'decision' => 'approve']), $service), 'SPV HRD cannot skip HRD Payroll');
    Auth::login($payroll);
    $controller->review(req(['ids' => [$row->id], 'decision' => 'approve']), $service);
    check(DB::table('attendances')->find($row->id)->verification === AV::SPV, 'HRD Payroll verification goes to SPV HRD');
    Auth::login($spv);
    $controller->review(req(['ids' => [$row->id], 'decision' => 'approve']), $service);
    $row = DB::table('attendances')->find($row->id);
    check($row->verification === AV::VERIFIED && $row->leader_by && $row->payroll_by && $row->spv_by && $row->status === 'Hadir', 'SPV HRD verification completes the attendance');

    // Leader's own attendance goes directly to SPV HRD and finishes in one decision.
    Auth::login($leaderUser);
    Carbon::setTestNow(Carbon::parse('2031-03-05 08:00:00'));
    $clock('in', $office['lat'], $office['lng']);
    Carbon::setTestNow(Carbon::parse('2031-03-05 17:00:00'));
    $clock('out', $office['lat'], $office['lng']);
    $own = DB::table('attendances')->where('employee_id', $leader->id)->first();
    $photos[] = $own->photo_in; $photos[] = $own->photo_out;
    check($own->verification === AV::SPV && !$own->approver_employee_id, 'Leader attendance goes directly to SPV HRD');
    Auth::login($payroll);
    denied(fn () => $controller->review(req(['ids' => [$own->id], 'decision' => 'approve']), $service), 'Payroll cannot approve leader attendance');
    Auth::login($spv);
    check(AV::queue()->pluck('attendances.id')->contains($own->id), 'SPV sees leader attendance in the approval queue');
    $controller->review(req(['ids' => [$own->id], 'decision' => 'approve']), $service);
    $own = DB::table('attendances')->find($own->id);
    check($own->verification === AV::VERIFIED && (int)$own->spv_by === (int)$spv->id && !$own->leader_by && !$own->payroll_by, 'One SPV decision completes leader attendance');

    foreach ([$legal, $payroll, $manager, $director] as $applicant) {
        Auth::login($applicant);
        Carbon::setTestNow(Carbon::parse('2031-03-05 08:00:00'));
        $clock('in', $office['lat'], $office['lng']);
        $direct = DB::table('attendances')->where('employee_id', $applicant->employee_id)->where('date', '2031-03-05')->first();
        $photos[] = $direct->photo_in;
        check($direct->verification === AV::SPV, $applicant->role.' attendance waits directly for SPV');
        Auth::login($spv);
        check(!AV::queue()->pluck('attendances.id')->contains($direct->id), $applicant->role.' attendance is hidden from approval before clock-out');
        denied(fn () => $controller->review(req(['ids' => [$direct->id], 'decision' => 'approve']), $service), 'SPV cannot approve '.$applicant->role.' before clock-out');
        Auth::login($applicant);
        Carbon::setTestNow(Carbon::parse('2031-03-05 17:00:00'));
        $notificationsBefore = DB::table('notifications')->where('user_id', $spv->id)->count();
        $clock('out', $office['lat'], $office['lng']);
        $direct = DB::table('attendances')->find($direct->id);
        $photos[] = $direct->photo_out;
        check(DB::table('notifications')->where('user_id', $spv->id)->count() === $notificationsBefore + 1, 'SPV receives notification for '.$applicant->role);
        denied(fn () => $controller->review(req(['ids' => [$direct->id], 'decision' => 'approve']), $service), $applicant->role.' cannot approve own attendance');
        Auth::login($leaderUser);
        denied(fn () => $controller->review(req(['ids' => [$direct->id], 'decision' => 'approve']), $service), 'Leader cannot approve '.$applicant->role.' attendance');
        Auth::login($spv);
        check(AV::queue()->pluck('attendances.id')->contains($direct->id), 'SPV sees '.$applicant->role.' attendance after clock-out');
        $controller->review(req(['ids' => [$direct->id], 'decision' => 'approve']), $service);
        $direct = DB::table('attendances')->find($direct->id);
        check($direct->verification === AV::VERIFIED && (int)$direct->spv_by === (int)$spv->id && !$direct->leader_by && !$direct->payroll_by, $applicant->role.' attendance completes after SPV approval only');
    }

    // SPV's attendance is approved only by the assigned director.
    Auth::login($spv);
    Carbon::setTestNow(Carbon::parse('2031-03-05 08:00:00'));
    $clock('in', $office['lat'], $office['lng']);
    $spvAttendance = DB::table('attendances')->where('employee_id', $spv->employee_id)->where('date', '2031-03-05')->first();
    $photos[] = $spvAttendance->photo_in;
    check($spvAttendance->verification === AV::DIRECTOR && (int)$spvAttendance->approver_employee_id === (int)$director->employee_id, 'SPV attendance is assigned to the director');
    Auth::login($director);
    denied(fn () => $controller->review(req(['ids' => [$spvAttendance->id], 'decision' => 'approve']), $service), 'Director cannot approve SPV before clock-out');
    Auth::login($spv);
    Carbon::setTestNow(Carbon::parse('2031-03-05 17:00:00'));
    $notificationsBefore = DB::table('notifications')->where('user_id', $director->id)->count();
    $clock('out', $office['lat'], $office['lng']);
    $spvAttendance = DB::table('attendances')->find($spvAttendance->id);
    $photos[] = $spvAttendance->photo_out;
    check(DB::table('notifications')->where('user_id', $director->id)->count() === $notificationsBefore + 1, 'Director receives notification for SPV attendance');
    denied(fn () => $controller->review(req(['ids' => [$spvAttendance->id], 'decision' => 'approve']), $service), 'SPV cannot approve own attendance');
    $otherSpv = $actor('spv_hrd');
    Auth::login($otherSpv);
    denied(fn () => $controller->review(req(['ids' => [$spvAttendance->id], 'decision' => 'approve']), $service), 'Another SPV cannot approve SPV attendance');
    $otherDirector = $actor('owner');
    Auth::login($otherDirector);
    denied(fn () => $controller->review(req(['ids' => [$spvAttendance->id], 'decision' => 'approve']), $service), 'Unassigned director cannot approve SPV attendance');
    Auth::login($director);
    check(AV::queue()->pluck('attendances.id')->contains($spvAttendance->id), 'Director sees SPV attendance in queue');
    Carbon::setTestNow(Carbon::parse('2031-04-02 09:00:00'));
    try { $service->validateAttendance($service->mutableMonth('2031-03'), false); check(false, 'Director approval pending blocks validation'); }
    catch (Illuminate\Validation\ValidationException $e) { check(str_contains($e->getMessage(), 'Direktur'), 'Pending director approval blocks payroll attendance validation'); }
    Carbon::setTestNow(Carbon::parse('2031-03-05 17:00:00'));
    $directorHtml = $controller->index(Request::create('/attendance', 'GET', ['month' => '2031-03']))->render();
    check(str_contains($directorHtml, AV::DIRECTOR) && str_contains($directorHtml, 'SPV HRD: Direktur'), 'Director page displays the SPV approval flow');
    $controller->review(req(['ids' => [$spvAttendance->id], 'decision' => 'approve']), $service);
    $spvAttendance = DB::table('attendances')->find($spvAttendance->id);
    check($spvAttendance->verification === AV::VERIFIED && (int)$spvAttendance->director_by === (int)$director->id && $spvAttendance->director_at && !$spvAttendance->payroll_by, 'Director approval completes SPV attendance and records its audit');

    Employee::whereIn('id', [$director->employee_id, $otherDirector->employee_id])->update(['status' => 'Nonaktif']);
    check(AV::approverFor($spv->employee) === null && AV::initial($spv->employee_id, null) === AV::DIRECTOR, 'SPV remains pending when no active director is available');
    Employee::whereIn('id', [$director->employee_id, $otherDirector->employee_id])->update(['status' => 'Aktif']);
    User::whereIn('id', [$spv->id, $otherSpv->id])->update(['role' => 'employee']);
    check(AV::initial($legal->employee_id, null) === AV::SPV, 'Staff attendance stays pending when no SPV account is available');
    User::whereIn('id', [$spv->id, $otherSpv->id])->update(['role' => 'spv_hrd']);

    // Rejection: counted as absent.
    Auth::login($staffUser);
    Carbon::setTestNow(Carbon::parse('2031-03-06 08:00:00'));
    $clock('in', $office['lat'], $office['lng']);
    Carbon::setTestNow(Carbon::parse('2031-03-06 17:00:00'));
    $clock('out', $office['lat'], $office['lng']);
    $bad = DB::table('attendances')->where('employee_id', $staff->id)->where('date', '2031-03-06')->first();
    $photos[] = $bad->photo_in; $photos[] = $bad->photo_out;
    Auth::login($leaderUser);
    denied(fn () => $controller->review(req(['ids' => [$bad->id], 'decision' => 'reject']), $service), 'Rejection needs a note');
    $controller->review(req(['ids' => [$bad->id], 'decision' => 'reject', 'note' => 'Foto bukan karyawan']), $service);
    $bad = DB::table('attendances')->find($bad->id);
    check($bad->verification === AV::REJECTED && $bad->status === 'Alpa', 'Rejected attendance is recorded as absent');

    // Pending attendance blocks payroll attendance validation.
    Auth::login($staffUser);
    Carbon::setTestNow(Carbon::parse('2031-03-07 08:00:00'));
    $clock('in', $office['lat'], $office['lng']);
    $pending = DB::table('attendances')->where('employee_id', $staff->id)->where('date', '2031-03-07')->first();
    $photos[] = $pending->photo_in;
    Carbon::setTestNow(Carbon::parse('2031-04-02 09:00:00'));
    Auth::login($spv);
    try { $service->validateAttendance($service->mutableMonth('2031-03'), false); check(false, 'Validation blocked'); }
    catch (\Throwable $e) { check(str_contains($e->getMessage(), 'menunggu persetujuan'), 'Payroll validation is blocked while attendance awaits approval'); }

    Auth::login($staffUser);
    check($controller->photo($row->id, 'in')->getStatusCode() === 200, 'Employee can open own attendance photo');
    Auth::login($legal);
    denied(fn () => $controller->photo($row->id, 'in'), 'Unrelated staff cannot open attendance photos');
    Auth::login($leaderUser);
    $html = $controller->index(Request::create('/attendance', 'GET', ['month' => '2031-03']))->render();
    check(str_contains($html, 'Persetujuan absensi') || str_contains($html, 'Rekap kehadiran'), 'Attendance page renders');
    echo 'SUCCESS: '.$checks.' attendance verification checks passed. All fixture data rolled back.'.PHP_EOL;
} finally {
    DB::rollBack();
    Carbon::setTestNow();
    foreach (array_filter($photos) as $photo) Storage::disk('local')->delete($photo);
}
