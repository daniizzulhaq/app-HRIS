<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\ModuleController;
use App\Http\Controllers\RecruitmentStructureController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++;
    echo 'PASS: '.$message.PHP_EOL;
}
function req(array $data = []): Request
{
    $request = Request::create('/recruitment/departments', 'POST', $data);
    $request->setLaravelSession(app('session')->driver());
    app()->instance('request', $request);
    return $request;
}
function invalid(callable $action, string $field): void
{
    try {
        $action();
        throw new RuntimeException('Invalid '.$field.' unexpectedly allowed');
    } catch (ValidationException $exception) {
        check(isset($exception->errors()[$field]), 'Invalid '.$field.' rejected');
    }
}

DB::beginTransaction();
try {
    Auth::login(User::where('role', 'hrd_legal')->firstOrFail());
    $structure = app(RecruitmentStructureController::class);
    $modules = app(ModuleController::class);
    $suffix = uniqid();
    $departmentData = ['name' => 'Test Department '.$suffix, 'code' => 'TEST-'.$suffix, 'description' => 'Recruitment test'];
    $department = $structure->department(req($departmentData))->getData()->department;
    check(DB::table('departments')->where('id', $department->id)->exists(), 'Legal can create recruitment department');
    invalid(fn () => $structure->department(req($departmentData)), 'code');
    $departmentData['name'] .= ' Updated';
    $department = $structure->department(req($departmentData), $department->id)->getData()->department;
    check($department->name === $departmentData['name'], 'Legal can update department');
    $positionData = ['name' => 'Test Auditor '.$suffix, 'department_id' => $department->id, 'level' => 2];
    $position = $structure->position(req($positionData))->getData()->position;
    check((int)$position->department_id === (int)$department->id, 'New position belongs to chosen department');
    invalid(fn () => $structure->position(req($positionData)), 'name');
    $positionData['name'] .= ' Senior';
    $position = $structure->position(req($positionData), $position->id)->getData()->position;
    check($position->name === $positionData['name'], 'Legal can update position');
    $otherDepartment = DB::table('departments')->where('id', '!=', $department->id)->value('id');
    invalid(fn () => $structure->position(req(array_replace($positionData, ['department_id' => $otherDepartment])), $position->id), 'department_id');
    invalid(fn () => $structure->position(req(array_replace($positionData, ['level' => 21]))), 'level');
    check(DB::table('audit_logs')->where('subject', 'Departemen')->where('record_id', $department->id)->count() === 2, 'Department create and edit are audited');

    $vacancyData = ['title' => 'Test Vacancy '.$suffix, 'department_id' => $department->id, 'position_id' => $position->id, 'slots' => 1, 'deadline' => '2026-12-30', 'status' => 'Dibuka', 'description' => 'Test qualifications'];
    $modules->store(req($vacancyData), 'vacancies');
    $vacancy = DB::table('vacancies')->where('title', $vacancyData['title'])->first();
    check((int)$vacancy->position_id === (int)$position->id, 'Vacancy saves department and position');
    invalid(fn () => $modules->update(req(array_replace($vacancyData, ['department_id' => $otherDepartment])), 'vacancies', $vacancy->id), 'position_id');
    check((int)DB::table('vacancies')->find($vacancy->id)->department_id === (int)$department->id, 'Invalid combination does not overwrite vacancy');
    $form = $modules->edit('vacancies', $vacancy->id)->render();
    check(str_contains($form, 'Tambah departemen') && str_contains($form, 'Edit departemen') && str_contains($form, 'Tambah jabatan'), 'Vacancy form includes inline management actions');
    check(str_contains($form, 'id="recruitment-structure"') && str_contains($form, $position->name), 'Vacancy form supplies position department relationships');
    check(str_contains($modules->show('vacancies', $vacancy->id)->render(), $position->name), 'Vacancy detail displays position');
    unset($vacancyData['position_id']);
    $vacancyData['title'] .= ' Legacy';
    $modules->store(req($vacancyData), 'vacancies');
    check(DB::table('vacancies')->where('title', $vacancyData['title'])->whereNull('position_id')->exists(), 'Existing flow without position remains valid');

    foreach (['hrd_payroll', 'owner', 'employee'] as $role) {
        Auth::login(User::where('role', $role)->firstOrFail());
        foreach (['department', 'position'] as $method) {
            try {
                $structure->$method(req($method === 'department' ? $departmentData : $positionData));
                throw new RuntimeException('Unauthorized write unexpectedly allowed');
            } catch (HttpException $exception) {
                check($exception->getStatusCode() === 403, $role.' cannot write recruitment '.$method);
            }
        }
    }
    echo "SUCCESS: $checks structure checks passed. All fixture data rolled back.".PHP_EOL;
} finally {
    DB::rollBack();
}
