<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\GovernmentReportingController;
use App\Http\Controllers\ModuleController;
use App\Services\GovernmentReportingSchedule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++; echo 'PASS: '.$message.PHP_EOL;
}
function req(array $data = []): Request {
    $request = Request::create('/data/compliance', 'POST', $data);
    $request->setLaravelSession(app('session')->driver()); app()->instance('request', $request); return $request;
}
function invalid(callable $action, string $message): void {
    try { $action(); throw new RuntimeException('FAIL: '.$message); }
    catch (ValidationException $exception) { check(true, $message); }
}

DB::beginTransaction();
try {
    Auth::login(User::where('role', 'hrd_legal')->firstOrFail());
    $schedule = app(GovernmentReportingSchedule::class);
    $controller = app(GovernmentReportingController::class);
    $modules = app(ModuleController::class);
    $year = 2030;
    check(count($schedule->entries($year)) === 29, 'Seven reporting types produce 29 annual agendas');
    foreach (['Q1' => '2030-04-30', 'Q2' => '2030-07-31', 'Q3' => '2030-10-31', 'Q4' => '2031-01-31'] as $slot => $date) {
        $entry = $schedule->find('Laporan Limbah B3', $year, $slot);
        check($entry['opens_at'] === null && $entry['deadline'] === $date, 'Laporan Limbah B3 '.$slot.' is due at end of following month');
    }
    foreach (['Laporan LKPM', 'Laporan SIINas'] as $type) {
        foreach (['Q1' => ['2030-04-01','2030-04-10'], 'Q2' => ['2030-07-01','2030-07-10'], 'Q3' => ['2030-10-01','2030-10-10'], 'Q4' => ['2031-01-01','2031-01-10']] as $slot=>$dates) {
            $entry = $schedule->find($type, $year, $slot);
            check([$entry['opens_at'], $entry['deadline']] === $dates, $type.' '.$slot.' uses correct window');
        }
    }
    foreach (['Laporan UKL UPL', 'Laporan LKU'] as $type) {
        check($schedule->find($type, $year, 'S1')['deadline'] === '2030-07-31', $type.' semester I ends in July');
        check($schedule->find($type, $year, 'S2')['deadline'] === '2031-01-31', $type.' semester II crosses year correctly');
    }
    check($schedule->find('Laporan SIINas (IKI)', $year, '02')['opens_at'] === '2030-02-12' && $schedule->find('Laporan SIINas (IKI)', $year, '02')['deadline'] === '2030-02-23', 'IKI reporting runs from day 12 through 23');
    check($schedule->find('Laporan Izin Genset', $year, 'YEAR')['deadline'] === '2030-01-31', 'Genset uses end of January of reporting year');
    invalid(fn () => $schedule->find('Laporan LKPM', $year, 'S1'), 'Wrong frequency period is rejected');
    invalid(fn () => $schedule->entries(2200), 'Out-of-range year is rejected');
    check($controller->schedule(req(['year'=>$year]), $schedule)->getData()->entries[0]->reporting_year === $year, 'Authenticated schedule endpoint returns calendar');
    $before = DB::table('compliance_reports')->count();
    $controller->generate(req(['year'=>$year]), $schedule);
    check(DB::table('compliance_reports')->count() === $before+29, 'Legal can create annual agenda');
    $q4 = DB::table('compliance_reports')->where('schedule_key', $schedule->find('Laporan LKPM',$year,'Q4')['schedule_key'])->first();
    DB::table('compliance_reports')->where('id',$q4->id)->update(['status'=>'Diproses','notes'=>'Preserve progress']);
    check($schedule->generate($year) === ['added'=>0,'skipped'=>29], 'Generating the same calendar twice skips all existing agendas');
    check(DB::table('compliance_reports')->find($q4->id)->notes === 'Preserve progress', 'Repeated generation preserves progress and notes');
    $view = $modules->index(req(['calendar_year'=>$year]),'compliance')->render();
    check(str_contains($view,'Jadwal pelaporan legal') && str_contains($view,'Buat agenda '.$year), 'Government administration displays calendar and generate control');
    $form = $modules->edit('compliance',$q4->id)->render();
    check(str_contains($form,'Laporan TKA') && str_contains($form,'Laporan Bipartit') && str_contains($form,'government-schedule'), 'Manual TKA/Bipartit and scheduled reporting available in form');
    $data = ['type'=>'Laporan LKPM','period'=>$q4->period,'opens_at'=>'2031-01-01','deadline'=>'2031-01-09','status'=>'Diproses','use_schedule'=>1,'schedule_year'=>$year,'schedule_slot'=>'Q4'];
    $modules->update(req($data),'compliance',$q4->id);
    check(DB::table('compliance_reports')->find($q4->id)->deadline === '2031-01-09', 'Scheduled report supports an adjusted internal deadline');
    invalid(fn () => $modules->store(req($data),'compliance'), 'Duplicate schedule is rejected on individual entry');
    invalid(fn () => $modules->update(req(array_replace($data,['deadline'=>'2030-12-31'])),'compliance',$q4->id), 'Deadline before opening date is rejected');
    invalid(fn () => $modules->update(req(array_replace($data,['status'=>'Dilaporkan'])),'compliance',$q4->id), 'Reported status still requires date, reference and evidence');
    Carbon::setTestNow('2031-01-05 08:00:00');
    Artisan::call('hris:remind');
    check(DB::table('notifications')->where('url','/data/compliance/'.$q4->id)->exists(), 'Generated report participates in existing deadline reminders');
    $notifications = DB::table('notifications')->count();
    Artisan::call('hris:remind');
    check(DB::table('notifications')->count() === $notifications, 'Repeated reminder command does not duplicate notifications in a day');
    Carbon::setTestNow();
    foreach (['owner','hrd_payroll','employee'] as $role) {
        Auth::login(User::where('role',$role)->firstOrFail());
        try { $controller->generate(req(['year'=>$year]),$schedule); throw new RuntimeException('Unauthorized generation allowed'); }
        catch (HttpException $exception) { check($exception->getStatusCode()===403,$role.' cannot generate legal agenda'); }
    }
    echo "SUCCESS: $checks government reporting checks passed. All fixture data rolled back.".PHP_EOL;
} finally { Carbon::setTestNow(); DB::rollBack(); }
