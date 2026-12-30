<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\AttendanceController;
use App\Models\Employee;
use App\Models\User;
use App\Support\Access;
use Database\Seeders\AttendanceTestingSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

$checks = 0;
function check(bool $ok, string $message): void {
    global $checks;
    if (! $ok) throw new RuntimeException('FAIL: '.$message);
    echo 'PASS: '.$message.PHP_EOL;
    $checks++;
}

$before = DB::table('users')->orderBy('id')->get()->toJson();
$disk = Storage::fake('local');
DB::beginTransaction();
try {
    (new AttendanceTestingSeeder)->run();
    $passwords = json_decode($disk->get('testing-accounts/passwords.json'), true);
    foreach (AttendanceTestingSeeder::ACCOUNTS as $a) {
        $user = User::where('email', $a['email'])->firstOrFail();
        check($user->name === $a['name'] && $user->role === $a['role'] && $user->employee->employee_number === $a['number'], 'Correct identity, NIPL and role for '.$a['name']);
        // An existing account keeps its password; only newly inserted accounts use this file.
        if (! collect(json_decode($before))->contains('email', $a['email'])) {
            check(Hash::check($passwords[$a['email']], $user->password), 'Generated password authenticates '.$a['name']);
        }
    }
    $snapshot = DB::table('users')->orderBy('id')->get()->toJson();
    $employees = DB::table('employees')->orderBy('id')->get()->toJson();
    (new AttendanceTestingSeeder)->run();
    check($snapshot === DB::table('users')->orderBy('id')->get()->toJson() && $employees === DB::table('employees')->orderBy('id')->get()->toJson(), 'Rerun preserves all existing accounts and employee data');

    $legal = User::where('email', 'annisa.aulia@ibl.test')->firstOrFail();
    Auth::login($legal);
    check(Access::can('attendance') && ! Access::can('attendance', true), 'Legal can open self attendance and cannot edit recaps');
    check(Access::employees()->pluck('id')->all() === [$legal->employee_id], 'Legal attendance is limited to own employee');
    check(! Access::can('employees') && ! Access::can('accounts') && ! Access::can('payroll'), 'Legal has no employee, account or payroll administration access');
    $view = app(AttendanceController::class)->index(Request::create('/attendance', 'GET'));
    check($view->getData()['employees']->pluck('id')->all() === [$legal->employee_id], 'Attendance controller scopes Legal employee choices');
    $html = $view->render();
    check(str_contains($html, 'ABSENSI SAYA HARI INI') && ! str_contains($html, 'Simpan rekap'), 'Legal attendance page renders without recap editing');

    $mia = User::where('email', 'mia.sumiati@ibl.test')->firstOrFail();
    $mia->update(['role' => 'employee']);
    $conflicted = DB::table('users')->orderBy('id')->get()->toJson();
    try {
        (new AttendanceTestingSeeder)->run();
        throw new RuntimeException('FAIL: Conflict must be rejected');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'Bentrok akun/NIPL'), 'Conflicting existing role is rejected');
    }
    check($conflicted === DB::table('users')->orderBy('id')->get()->toJson(), 'Conflict leaves existing users untouched');
    echo 'SUCCESS: '.$checks.' checks passed; database rolled back.'.PHP_EOL;
} finally {
    DB::rollBack();
    $disk->delete('testing-accounts/passwords.json');
}
