<?php

// Verify recruitment persistence and views without retaining test candidates.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\ModuleController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

$checks = 0;
function check($condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAIL: '.$message);
    }
    $checks++;
    echo 'PASS: '.$message.PHP_EOL;
}

function req(array $data = [], string $method = 'POST'): Request
{
    $request = Request::create('/data/applicants', $method, $data);
    $request->setLaravelSession(app('session')->driver());
    app()->instance('request', $request);
    return $request;
}

DB::beginTransaction();
try {
    Auth::login(User::where('role', 'hrd_legal')->firstOrFail());
    $controller = app(ModuleController::class);
    $data = ['vacancy_id' => DB::table('vacancies')->value('id'), 'name' => 'Integration Candidate', 'email' => uniqid().'@integration.test', 'phone' => '081234567890', 'source' => 'Glints', 'stage' => 'Lamaran'];
    $controller->store(req($data), 'applicants');
    $candidate = DB::table('applicants')->where('email', $data['email'])->first();
    check($candidate->source === 'Glints', 'Application source is saved');

    $list = $controller->index(req(['q' => 'Glints'], 'GET'), 'applicants');
    check($list->getData()['rows']->contains('id', $candidate->id), 'Candidates can be searched by source');
    check(str_contains($list->render(), 'Platform'), 'Candidate list displays source column');
    check(str_contains($controller->show('applicants', $candidate->id)->render(), 'Glints'), 'Candidate detail displays saved source');
    $form = $controller->edit('applicants', $candidate->id)->render();
    check(str_contains($form, 'value="Glints" selected') && str_contains($form, 'JobStreet') && str_contains($form, 'Gmail'), 'Edit form retains source and offers platform choices');

    $controller->update(req(array_replace($data, ['source' => 'JobStreet']), 'PUT'), 'applicants', $candidate->id);
    check(DB::table('applicants')->find($candidate->id)->source === 'JobStreet', 'Source can be updated');
    try {
        $controller->update(req(array_replace($data, ['source' => 'Invalid platform']), 'PUT'), 'applicants', $candidate->id);
        throw new RuntimeException('Invalid source unexpectedly allowed');
    } catch (ValidationException $exception) {
        check(isset($exception->errors()['source']), 'Invalid source is rejected');
    }
    check(DB::table('applicants')->find($candidate->id)->source === 'JobStreet', 'Invalid source does not overwrite candidate');

    unset($data['source']);
    $data['email'] = uniqid().'@integration.test';
    $controller->store(req($data), 'applicants');
    $legacy = DB::table('applicants')->where('email', $data['email'])->first();
    check($legacy && $legacy->source === null, 'Candidate without known source remains supported');
    $controller->update(req($data, 'PUT'), 'applicants', $legacy->id);
    check(DB::table('applicants')->find($legacy->id)->source === null, 'Candidate without source can still be edited');

    Auth::login(User::where('role', 'hrd_payroll')->firstOrFail());
    try {
        $controller->update(req(array_replace($data, ['source' => 'Gmail']), 'PUT'), 'applicants', $candidate->id);
        throw new RuntimeException('Unauthorized source update unexpectedly allowed');
    } catch (HttpException $exception) {
        check($exception->getStatusCode() === 403, 'Payroll cannot edit recruitment sources');
    }
    echo "SUCCESS: $checks recruitment checks passed. Test candidates rolled back.".PHP_EOL;
} finally {
    DB::rollBack();
}
