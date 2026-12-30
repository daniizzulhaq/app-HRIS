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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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

    $spv = User::where('role', 'spv_hrd')->firstOrFail();
    $payroll = User::where('role', 'hrd_payroll')->firstOrFail();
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

    // Leader's own attendance: SPV HRD is the superior, so SPV does not verify twice.
    Auth::login($leaderUser);
    Carbon::setTestNow(Carbon::parse('2031-03-05 08:00:00'));
    $clock('in', $office['lat'], $office['lng']);
    Carbon::setTestNow(Carbon::parse('2031-03-05 17:00:00'));
    $clock('out', $office['lat'], $office['lng']);
    $own = DB::table('attendances')->where('employee_id', $leader->id)->first();
    $photos[] = $own->photo_in; $photos[] = $own->photo_out;
    check((int)$own->approver_employee_id === (int)$spv->employee_id, 'Leader attendance goes to SPV HRD');
    Auth::login($spv);
    $controller->review(req(['ids' => [$own->id], 'decision' => 'approve']), $service);
    Auth::login($payroll);
    $controller->review(req(['ids' => [$own->id], 'decision' => 'approve']), $service);
    $otherSpv = User::where('role', 'spv_hrd')->whereNotNull('employee_id')->where('employee_id', '!=', $spv->employee_id)->where('employee_id', '!=', $leader->id)->first();
    if ($otherSpv) {
        check(DB::table('attendances')->find($own->id)->verification === AV::SPV, 'When another SPV exists, that SPV verifies after Payroll');
        Auth::login($otherSpv);
        $controller->review(req(['ids' => [$own->id], 'decision' => 'approve']), $service);
    }
    check(DB::table('attendances')->find($own->id)->verification === AV::VERIFIED, 'SPV who approved as superior does not verify twice');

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
    Auth::login(User::where('role', 'hrd_legal')->firstOrFail());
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
