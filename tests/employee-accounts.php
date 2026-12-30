<?php

// Isolated database: this script never changes operational employees or accounts.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ModuleController;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

config([
    'database.default' => 'employee_account_test',
    'database.connections.employee_account_test' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:', 'url' => null]),
    'session.driver' => 'array',
    'hashing.bcrypt.rounds' => 4,
]);
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (! $condition) throw new RuntimeException('FAIL: '.$message);
    $checks++;
    echo 'PASS: '.$message.PHP_EOL;
}
function req(array $data = [], string $method = 'POST'): Request
{
    $request = Request::create('/data/employees', $method, $data);
    $request->setLaravelSession(app('session')->driver());
    $request->setUserResolver(fn () => Auth::user());
    app()->instance('request', $request);
    return $request;
}
function invalid(callable $action, string $field): void
{
    try {
        $action();
        throw new RuntimeException('FAIL: Invalid '.$field.' unexpectedly accepted');
    } catch (ValidationException $e) {
        check(isset($e->errors()[$field]), 'Invalid '.$field.' rejected');
    }
}
function html($response): string
{
    return $response instanceof Illuminate\Http\Response ? $response->getContent() : $response->render();
}

$stamp = ['created_at' => now(), 'updated_at' => now()];
$department = DB::table('departments')->insertGetId(['name' => 'Test Department', 'code' => 'TEST'] + $stamp);
$position = DB::table('positions')->insertGetId(['name' => 'Staff', 'department_id' => $department, 'level' => 1] + $stamp);
$shift = DB::table('shifts')->insertGetId(['name' => 'Regular', 'start_time' => '08:00', 'end_time' => '17:00'] + $stamp);
$payroll = User::create(['name' => 'HRD Payroll', 'email' => 'payroll@example.test', 'password' => 'Integration!2026', 'role' => 'hrd_payroll']);
Auth::login($payroll);
req();
$modules = app(ModuleController::class);
$data = [
    'employee_number' => 'TEST-001', 'name' => 'Karyawan Baru', 'email' => 'new@example.test',
    'department_id' => $department, 'position_id' => $position, 'shift_id' => $shift,
    'gender' => 'Laki-laki', 'marital_status' => 'Belum menikah', 'tax_status' => 'TK/0',
    'joined_at' => '2026-12-01', 'employment_type' => 'PKWTT', 'status' => 'Aktif', 'leave_quota' => 12,
];

check(str_contains($modules->create('employees')->render(), 'Akun karyawan dibuat otomatis'), 'Creation form explains automatic login creation');
$response = $modules->store(req($data + ['role' => 'spv_hrd', 'password' => 'Attacker!2026']), 'employees');
$employee = Employee::where('employee_number', 'TEST-001')->firstOrFail();
$user = User::where('employee_id', $employee->id)->firstOrFail();
$account = session('employee_account');
$password = Crypt::decryptString($account['password']);
check($response->getTargetUrl() === route('modules.show', ['employees', $employee->id]), 'Successful save redirects to employee details');
check($user->name === $data['name'] && $user->email === $data['email'] && $user->role === 'employee', 'Employee receives a linked account with fixed Karyawan role');
check($password === 'password' && $user->password !== $password && Hash::check($password, $user->password) && ! Hash::check('Attacker!2026', $user->password), 'Automatic account uses hashed default password and ignores submitted password');
check($account['password'] !== $password, 'Initial password is encrypted in the temporary session');
check(Auth::attempt(['email' => $data['email'], 'password' => 'password']), 'New employee can log in with the default password');
Auth::login($payroll);
check(DB::table('audit_logs')->where('action', 'Membuat akun otomatis')->where('record_id', $user->id)->exists()
    && ! str_contains(DB::table('audit_logs')->get()->toJson(), $password), 'Automatic account creation is audited without the password');

$owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'Integration!2026', 'role' => 'owner']);
Auth::login($owner);
check(! str_contains(html($modules->show('employees', $employee->id)), 'Akun karyawan berhasil dibuat'), 'Other roles viewing the employee cannot see the initial credentials panel');
Auth::login($payroll);
$detail = $modules->show('employees', $employee->id);
check(str_contains(html($detail), '<code>password</code>') && str_contains(html($detail), 'new@example.test'), 'Creator sees the initial login details after saving');
check(str_contains($detail->headers->get('Cache-Control'), 'no-store'), 'Credential response disables browser caching');
check(! session()->has('employee_account') && ! str_contains(html($modules->show('employees', $employee->id)), 'Akun karyawan berhasil dibuat'), 'Initial credentials panel is consumed once and absent on refresh');

Auth::login($user);
$auth = app(AuthController::class);
check(str_contains(app(DashboardController::class)->profile()->render(), 'name="current_password"'), 'Employee profile provides the self-service password form');
$newPassword = 'KaryawanBaru!2026';
$passwordData = ['current_password' => 'password', 'password' => $newPassword, 'password_confirmation' => $newPassword];
invalid(fn () => $auth->password(req(array_replace($passwordData, ['current_password' => 'wrong']), 'PUT')), 'current_password');
invalid(fn () => $auth->password(req(array_replace($passwordData, ['password_confirmation' => 'different']), 'PUT')), 'password');
invalid(fn () => $auth->password(req(array_replace($passwordData, ['password' => 'short', 'password_confirmation' => 'short']), 'PUT')), 'password');
check(Hash::check('password', $user->fresh()->password), 'Rejected password changes preserve the current password');
$auth->password(req($passwordData, 'PUT'));
check(Auth::validate(['email' => $data['email'], 'password' => $newPassword])
    && ! Auth::validate(['email' => $data['email'], 'password' => 'password']), 'Employee can change their own password and the default no longer logs in');
check(Hash::check('Integration!2026', $payroll->fresh()->password) && Hash::check('Integration!2026', $owner->fresh()->password), 'Self-service change preserves other account passwords');
Auth::login($payroll);
$user->refresh();

$count = User::count();
$hash = $user->password;
$user->update(['role' => 'leader']);
$modules->update(req(array_replace($data, ['phone' => '08123456789']), 'PUT'), 'employees', $employee->id);
check(User::count() === $count && $user->fresh()->password === $hash && $user->fresh()->role === 'leader' && ! session()->has('employee_account'), 'Employee edit preserves account, password and assigned role');

invalid(fn () => $modules->store(req($data), 'employees'), 'employee_number');
invalid(fn () => $modules->store(req(array_replace($data, ['employee_number' => 'TEST-002', 'email' => $payroll->email])), 'employees'), 'email');
check(! Employee::where('employee_number', 'TEST-002')->exists() && User::count() === $count, 'Existing account email cannot create a partial employee or take over an account');

$employeeCount = Employee::count();
$auditCount = DB::table('audit_logs')->count();
$failure = new RuntimeException('Simulated account storage failure');
User::creating(function () use ($failure) { throw $failure; });
try {
    $modules->store(req(array_replace($data, ['employee_number' => 'TEST-003', 'email' => 'failed@example.test'])), 'employees');
    throw new RuntimeException('FAIL: Account failure unexpectedly accepted');
} catch (RuntimeException $e) {
    check($e === $failure, 'Account creation failure propagates');
} finally {
    User::flushEventListeners();
}
check(Employee::count() === $employeeCount && User::count() === $count && DB::table('audit_logs')->count() === $auditCount && ! session()->has('employee_account'), 'Failed account creation rolls back employee and audit records');

$modules->store(req(array_replace($data, ['employee_number' => 'TEST-004', 'email' => 'second@example.test'])), 'employees');
$second = session('employee_account');
check(Crypt::decryptString($second['password']) === 'password'
    && Hash::check('password', User::where('email', 'second@example.test')->firstOrFail()->password)
    && Hash::check($newPassword, $user->fresh()->password), 'Next employee receives the default without resetting an existing password');
check(! str_contains(html($modules->show('employees', $employee->id)), 'Akun karyawan berhasil dibuat'), 'Credentials are displayed only on the matching employee details');

Auth::login($user);
try {
    $modules->store(req(array_replace($data, ['employee_number' => 'TEST-005', 'email' => 'denied@example.test'])), 'employees');
    throw new RuntimeException('FAIL: Unauthorized creation unexpectedly accepted');
} catch (HttpException $e) {
    check($e->getStatusCode() === 403 && ! Employee::where('employee_number', 'TEST-005')->exists(), 'Unauthorized users cannot create employees or accounts');
}

echo 'SUCCESS: '.$checks.' checks passed using an isolated in-memory database.'.PHP_EOL;
