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
use App\Support\Access;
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
function forbidden(callable $action, string $message): void
{
    try {
        $action();
        throw new RuntimeException('FAIL: '.$message);
    } catch (HttpException $e) {
        check($e->getStatusCode() === 403, $message);
    }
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

check(str_contains($modules->create('employees')->render(), 'Data karyawan dan akun dalam satu form'), 'Creation form explains combined employee and login creation');
$response = $modules->store(req($data + ['role' => 'spv_hrd']), 'employees');
$employee = Employee::where('employee_number', 'TEST-001')->firstOrFail();
$user = User::where('employee_id', $employee->id)->firstOrFail();
$account = session('employee_account');
$password = Crypt::decryptString($account['password']);
check($response->getTargetUrl() === route('modules.show', ['employees', $employee->id]), 'Successful save redirects to employee details');
check($user->name === $data['name'] && $user->email === $data['email'] && $user->role === 'employee', 'Omitted account role defaults to Karyawan and ignores unrelated role input');
check($password === 'password' && $user->password !== $password && Hash::check($password, $user->password), 'Automatic account uses the hashed default password when omitted');
check($account['password'] !== $password, 'Initial password is encrypted in the temporary session');
check(Auth::attempt(['email' => $data['email'], 'password' => 'password']), 'New employee can log in with the default password');
Auth::login($payroll);
check(DB::table('audit_logs')->where('action', 'Membuat akun otomatis')->where('record_id', $user->id)->exists()
    && ! str_contains(DB::table('audit_logs')->get()->toJson(), $password), 'Automatic account creation is audited without the password');

$owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'Integration!2026', 'role' => 'owner']);
Auth::login($owner);
check(! str_contains(html($modules->show('employees', $employee->id)), 'Akun login berhasil dibuat'), 'Other roles viewing the employee cannot see the initial credentials panel');
Auth::login($payroll);
$detail = $modules->show('employees', $employee->id);
check(str_contains(html($detail), '<code>password</code>') && str_contains(html($detail), 'new@example.test'), 'Creator sees the initial login details after saving');
check(str_contains($detail->headers->get('Cache-Control'), 'no-store'), 'Credential response disables browser caching');
check(! session()->has('employee_account') && ! str_contains(html($modules->show('employees', $employee->id)), 'Akun login berhasil dibuat'), 'Initial credentials panel is consumed once and absent on refresh');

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
check(! str_contains(html($modules->show('employees', $employee->id)), 'Akun login berhasil dibuat'), 'Credentials are displayed only on the matching employee details');

Auth::login($user);
try {
    $modules->store(req(array_replace($data, ['employee_number' => 'TEST-005', 'email' => 'denied@example.test'])), 'employees');
    throw new RuntimeException('FAIL: Unauthorized creation unexpectedly accepted');
} catch (HttpException $e) {
    check($e->getStatusCode() === 403 && ! Employee::where('employee_number', 'TEST-005')->exists(), 'Unauthorized users cannot create employees or accounts');
}

// Both permitted roles can create all seven account roles through the employee form.
$spv = User::create(['name' => 'SPV', 'email' => 'spv@example.test', 'password' => 'Integration!2026', 'role' => 'spv_hrd']);
foreach ([$payroll, $spv] as $creator) {
    Auth::login($creator);
    req();
    $form = $modules->create('employees')->render();
    check(Access::can('employees', true) && str_contains($form, 'name="account_role"') && str_contains($form, 'Simpan data &amp; akun'), $creator->role.' sees the combined employee/account form');
    check(! str_contains($form, 'href="/data/accounts"'), $creator->role.' navigation uses a single employee menu');
    foreach (Access::ROLES as $role => $label) {
        check(str_contains($form, 'value="'.$role.'"'), $creator->role.' can select '.$role);
        $key = $creator->role.'-'.$role;
        $newData = array_replace($data, ['employee_number' => $key, 'name' => $label.' Test', 'email' => $key.'@example.test',
            'account_role' => $role, 'password' => 'RoleAccount!2026', 'password_confirmation' => 'RoleAccount!2026']);
        $modules->store(req($newData), 'employees');
        $newEmployee = Employee::where('employee_number', $key)->firstOrFail();
        $newUser = User::where('employee_id', $newEmployee->id)->firstOrFail();
        check($newUser->role === $role && $newUser->email === $newEmployee->email && Hash::check('RoleAccount!2026', $newUser->password), $creator->role.' creates linked employee and '.$role.' account together');
        check(Auth::validate(['email' => $newUser->email, 'password' => 'RoleAccount!2026']), 'Created '.$role.' account can authenticate');
        $newDetail = html($modules->show('employees', $newEmployee->id));
        check(str_contains($newDetail, $label) && str_contains($newDetail, '<code>RoleAccount!2026</code>'), 'Initial credentials show the selected '.$role.' role');
    }
    check($modules->create('accounts')->getTargetUrl() === route('modules.create', 'employees'), 'Old account creation link redirects for '.$creator->role);
    check($modules->index(req([], 'GET'), 'accounts')->getTargetUrl() === route('modules.index', 'employees'), 'Old account list redirects for '.$creator->role);
    check($modules->edit('accounts', $user->id)->getTargetUrl() === route('modules.edit', ['employees', $employee->id]), 'Old account edit redirects to the linked employee');
    forbidden(fn () => $modules->store(req(['role' => 'owner']), 'accounts'), 'Standalone account creation is disabled for '.$creator->role);
}

Auth::login($payroll);
invalid(fn () => $modules->store(req(array_replace($data, ['employee_number' => 'BAD-ROLE', 'email' => 'bad-role@example.test', 'account_role' => 'admin'])), 'employees'), 'account_role');
invalid(fn () => $modules->store(req(array_replace($data, ['employee_number' => 'BAD-PASSWORD', 'email' => 'bad-password@example.test', 'password' => 'short', 'password_confirmation' => 'short'])), 'employees'), 'password');
invalid(fn () => $modules->store(req(array_replace($data, ['employee_number' => 'BAD-CONFIRM', 'email' => 'bad-confirm@example.test', 'password' => 'RoleAccount!2026', 'password_confirmation' => 'different'])), 'employees'), 'password');
check(! Employee::where('employee_number', 'like', 'BAD-%')->exists(), 'Invalid account inputs create no partial employee');

// Changes to the linked account also live in Data karyawan.
$editData = array_replace($data, ['name' => 'Nama Diperbarui', 'email' => 'updated@example.test', 'account_role' => 'owner']);
$modules->update(req($editData, 'PUT'), 'employees', $employee->id);
$user->refresh();
check($user->name === 'Nama Diperbarui' && $user->email === 'updated@example.test' && $user->role === 'owner' && Hash::check($newPassword, $user->password), 'Employee edit synchronizes name, login email and selected role while retaining the password');
invalid(fn () => $modules->update(req(array_replace($editData, ['email' => $payroll->email]), 'PUT'), 'employees', $employee->id), 'email');
check($user->fresh()->email === 'updated@example.test' && $employee->fresh()->email === 'updated@example.test', 'Duplicate login email leaves both employee and account unchanged');
$modules->update(req($editData + ['password' => 'ResetAccount!2026', 'password_confirmation' => 'ResetAccount!2026'], 'PUT'), 'employees', $employee->id);
check(Hash::check('ResetAccount!2026', $user->fresh()->password) && str_contains(html($modules->show('employees', $employee->id)), 'Password akun berhasil diperbarui'), 'Password reset uses employee edit and displays credentials once');

$beforeEdit = $employee->fresh()->toArray();
$updateFailure = new RuntimeException('Simulated account update failure');
User::updating(function () use ($updateFailure) { throw $updateFailure; });
try {
    $modules->update(req(array_replace($editData, ['name' => 'Should Roll Back']), 'PUT'), 'employees', $employee->id);
    throw new RuntimeException('FAIL: Account update failure unexpectedly accepted');
} catch (RuntimeException $e) {
    check($e === $updateFailure, 'Account update failure propagates');
} finally {
    User::flushEventListeners();
}
check($employee->fresh()->toArray() === $beforeEdit, 'Account update failure rolls back employee changes');

foreach (['owner', 'manager', 'leader', 'hrd_legal', 'employee'] as $role) {
    $viewer = User::where('email', 'hrd_payroll-'.$role.'@example.test')->firstOrFail();
    Auth::login($viewer);
    check(! Access::can('employees', true), $role.' has no employee/account write access');
    forbidden(fn () => $modules->create('employees'), $role.' cannot open the creation form');
    forbidden(fn () => $modules->store(req(array_replace($data, ['employee_number' => 'DENIED-'.$role, 'email' => 'denied-'.$role.'@example.test', 'account_role' => 'owner'])), 'employees'), $role.' cannot create any account role directly');
    forbidden(fn () => $modules->update(req($editData, 'PUT'), 'employees', $employee->id), $role.' cannot change employee or account data directly');
}

// An administrator's own role and password continue to use the existing account safeguards.
$ownAdmin = User::where('email', 'hrd_payroll-spv_hrd@example.test')->firstOrFail();
Auth::login($ownAdmin);
$ownData = array_replace($data, ['employee_number' => 'hrd_payroll-spv_hrd', 'email' => $ownAdmin->email]);
check(str_contains($modules->edit('employees', $ownAdmin->employee_id)->render(), 'Role akun Anda sendiri tetap dipertahankan'), 'Own account form explains role protection');
invalid(fn () => $modules->update(req($ownData + ['account_role' => 'owner'], 'PUT'), 'employees', $ownAdmin->employee_id), 'account_role');
invalid(fn () => $modules->update(req($ownData + ['password' => 'ResetAccount!2026', 'password_confirmation' => 'ResetAccount!2026'], 'PUT'), 'employees', $ownAdmin->employee_id), 'password');

echo 'SUCCESS: '.$checks.' checks passed using an isolated in-memory database.'.PHP_EOL;
