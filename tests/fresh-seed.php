<?php

// Run immediately after migrate:fresh --seed on a testing database.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\DashboardController;
use App\Models\User;
use App\Support\Access;
use App\Support\Approval;
use Database\Seeders\AttendanceTestingSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

$checks = 0;
function check(bool $ok, string $message): void {
    global $checks;
    if (! $ok) throw new RuntimeException('FAIL: '.$message);
    $checks++;
    echo 'PASS: '.$message.PHP_EOL;
}

check(User::count() === 6 && DB::table('employees')->count() === 6, 'Fresh seed contains exactly six accounts and six employees');
check(User::pluck('role')->sort()->values()->all() === collect(['owner', 'spv_hrd', 'hrd_payroll', 'hrd_legal', 'leader', 'employee'])->sort()->values()->all(), 'Only the six requested roles exist');
check(DB::table('departments')->count() === 3 && DB::table('positions')->count() === 6 && DB::table('shifts')->count() === 1, 'Only required organization and shift masters exist');
check(DB::table('company_settings')->count() === 1 && DB::table('company_settings')->value('director') === 'Suyanto', 'Company setting has Suyanto as director');
foreach (['attendances', 'attendance_locations', 'leave_requests', 'compensations', 'contracts', 'documents', 'family_members', 'career_histories', 'payroll_policies', 'payroll_periods', 'payroll_items', 'payroll_adjustments', 'vacancies', 'applicants', 'performance_reviews', 'kpi_indicators', 'compliance_reports', 'legal_reports', 'recruitment_reports', 'disciplinary_letters', 'letters', 'notifications', 'audit_logs'] as $table) {
    check(DB::table($table)->count() === 0, 'No demo rows in '.$table);
}
$passwords = json_decode(Storage::disk('local')->get('testing-accounts/passwords.json'), true);
foreach (AttendanceTestingSeeder::ACCOUNTS as $account) {
    $user = User::with('employee.manager')->where('email', $account['email'])->firstOrFail();
    check(Hash::check($passwords[$account['email']], $user->password), 'Password authenticates '.$user->name);
    check($user->employee->manager?->employee_number === $account['manager'], 'Correct reporting line for '.$user->name);
    check(Approval::approverFor($user->employee) === $user->employee->manager_id, 'Approval resolves to configured superior for '.$user->name);
    Auth::login($user);
    $request = Request::create('/', 'GET');
    $response = app(DashboardController::class)->index($request);
    check($response instanceof \Illuminate\Http\RedirectResponse || strlen($response->render()) > 500, 'Dashboard works with empty transactions for '.$user->name);
    check(strlen(app(DashboardController::class)->profile()->render()) > 500, 'Profile works without salary or contracts for '.$user->name);
    if (Access::can('attendance')) {
        $view = app(AttendanceController::class)->index(Request::create('/attendance', 'GET'));
        check(str_contains($view->render(), 'Lokasi kantor belum diatur'), 'Attendance page opens with office setup notice for '.$user->name);
    }
}
$snapshot = fn () => json_encode(array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(), ['users', 'employees', 'departments', 'positions', 'shifts', 'company_settings']));
$before = $snapshot();
DB::beginTransaction();
try {
    (new DatabaseSeeder)->run();
    check($before === $snapshot(), 'Default seeder rerun preserves users, passwords and masters without duplicates');
} finally {
    DB::rollBack();
}
echo 'SUCCESS: '.$checks.' fresh seed checks passed.'.PHP_EOL;
