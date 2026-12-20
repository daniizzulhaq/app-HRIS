<?php

// Candidate spreadsheet checks; every database fixture is rolled back.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\ApplicantSpreadsheetController;
use App\Http\Controllers\ModuleController;
use App\Models\User;
use App\Services\ApplicantSpreadsheet;
use App\Support\ApplicantData;
use App\Support\RecruitmentPlatforms;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpException;

$checks = 0;
$files = [];
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++;
    echo 'PASS: '.$message.PHP_EOL;
}
function req(array $data = []): Request
{
    $request = Request::create('/recruitment/candidates/import', 'POST', $data);
    $request->setLaravelSession(app('session')->driver());
    app()->instance('request', $request);
    return $request;
}
function fileFor(array $data, string $format = 'Xlsx'): UploadedFile
{
    global $files;
    $path = sys_get_temp_dir().'/peopleos-candidates-'.uniqid().'.'.strtolower($format);
    $files[] = $path;
    $workbook = new Spreadsheet;
    $workbook->getActiveSheet()->fromArray(ApplicantSpreadsheet::HEADERS, null, 'A1');
    foreach ($data as $index => $row) {
        foreach ($row as $column => $value) {
            if ($value !== null) $workbook->getActiveSheet()->setCellValueExplicit([$column + 1, $index + 2], $value, is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        }
    }
    IOFactory::createWriter($workbook, $format)->save($path);
    $workbook->disconnectWorksheets();
    return new UploadedFile($path, basename($path), null, null, true);
}
function invalid(callable $action, string $message): void
{
    try { $action(); throw new RuntimeException('FAIL: '.$message); }
    catch (ValidationException $exception) { check(true, $message); }
}

DB::beginTransaction();
try {
    $legal = User::where('role', 'hrd_legal')->firstOrFail();
    Auth::login($legal);
    $service = app(ApplicantSpreadsheet::class);
    $controller = app(ApplicantSpreadsheetController::class);
    $modules = app(ModuleController::class);
    $suffix = uniqid();
    $sample = [
        [1, '1 Oktober 2026', 'Sandi '.$suffix, 'EXIM', '005', 'JOBSTREET', '08556369585', 'TIDAK', null, null, null],
        [2, '1 Oktober 2026', 'Rifky '.$suffix, 'AUDIT', '004', 'GLINTS', '085715866349', 'HADIR', '12/10/2026', 'DITERIMA', '15/10/2026'],
        [2, '1 Oktober 2026', 'Fauzan '.$suffix, 'AUDIT', '002', 'GMAIL', '085715866349', 'HADIR', '12/10/2026', 'DITOLAK', null],
    ];
    $file = fileFor($sample);
    $rows = $service->read($file);
    check(count($rows) === 3 && !array_filter($rows, fn ($row) => $row['errors']), 'Exact 11-column sample validates, including repeated serial number');
    check($rows[0]['data']['call_date'] === '2026-10-01' && $rows[1]['data']['follow_up_at'] === '2026-10-12', 'Indonesian and day/month/year dates parsed');
    check($rows[0]['data']['account_number'] === '005' && $rows[0]['data']['phone'] === '08556369585', 'Account and phone leading zeroes retained');
    check($rows[2]['data']['source'] === 'Gmail' && $rows[2]['data']['decision'] === 'Ditolak', 'GMAIL alias and rejected outcome retained');
    $before = DB::table('applicants')->count();
    $previewRequest = req();
    $previewRequest->files->set('file', $file);
    $controller->preview($previewRequest, $service);
    check(DB::table('applicants')->count() === $before, 'Preview never writes candidates');
    $token = $previewRequest->session()->get('applicant_import.token');
    $html = $controller->review(req(), $token, $service)->render();
    check(str_contains($html, 'EXIM') && str_contains($html, 'Simpan import'), 'Preview renders imported divisions and save action');
    $controller->store(req(), $token, $service);
    check(DB::table('applicants')->count() === $before + 3, 'Confirmed import creates all three candidates');
    $candidate = DB::table('applicants')->where('name', 'Rifky '.$suffix)->first();
    check($candidate->vacancy_id === null && $candidate->email === null && $candidate->division === 'AUDIT', 'Import accepts literal BAGIAN without lowongan or email');
    check($candidate->stage === 'Diterima' && $candidate->start_date === '2026-10-15', 'Accepted result and start date saved');
    $report = app(\App\Http\Controllers\ReportController::class)->index(req(['type' => 'recruitment', 'from' => '2026-10-01', 'to' => '2026-10-31']));
    check($report->getData()['rows']->filter(fn ($row) => str_contains($row[2], $suffix))->count() === 3, 'Recruitment report includes spreadsheet-only candidates by call date');
    check(!req()->session()->has('applicant_import'), 'Confirmation consumes preview token');
    try { $controller->review(req(), $token, $service); throw new RuntimeException('Used token accepted'); }
    catch (HttpException $exception) { check($exception->getStatusCode() === 404, 'Consumed preview cannot be reused'); }
    $counts = $service->save($rows);
    check($counts === ['added' => 0, 'updated' => 0, 'skipped' => 3], 'Repeated import skips existing candidates');
    DB::table('applicants')->where('id', $candidate->id)->update(['email' => 'retained@example.test', 'notes' => 'Retain CV and notes']);
    $changed = $sample;
    $changed[1][9] = 'DITOLAK';
    $changed[1][10] = null;
    $changedRows = $service->read(fileFor($changed));
    $counts = $service->save($changedRows, true);
    $updated = DB::table('applicants')->find($candidate->id);
    check($counts['updated'] === 3 && $updated->decision === 'Ditolak' && $updated->start_date === null, 'Explicit update mode applies changed spreadsheet outcomes');
    check($updated->email === 'retained@example.test' && $updated->notes === 'Retain CV and notes', 'Spreadsheet updates preserve non-spreadsheet data');
    $list = $modules->index(req(['q' => $suffix]), 'applicants');
    check($list->getData()['rows']->total() === 3 && str_contains($list->render(), 'Import data'), 'Candidate list searches imported data and offers import/export');
    $form = $modules->edit('applicants', $candidate->id)->render();
    foreach (['Bogor Career', 'SatuKerja', 'Direct', 'Karirhub', 'Pintarnya', 'Webmail', 'Email'] as $platform) check(str_contains($form, $platform), 'Candidate form offers '.$platform);
    check(str_contains($form, 'value="AUDIT"') && !str_contains($form, 'name="email" id="field-email" value="retained@example.test" required'), 'Imported candidate can be edited without forced email or lowongan');

    $export = $controller->export(req(['q' => $suffix]), $service);
    ob_start(); $export->sendContent(); $binary = ob_get_clean();
    $exportPath = sys_get_temp_dir().'/peopleos-export-'.$suffix.'.xlsx';
    $files[] = $exportPath;
    file_put_contents($exportPath, $binary);
    $exported = IOFactory::load($exportPath);
    check($exported->getActiveSheet()->rangeToArray('A1:K1')[0] === ApplicantSpreadsheet::HEADERS, 'Export uses exactly the 11 template headers');
    check($exported->getActiveSheet()->getCell('E2')->getValue() === '005' && $exported->getActiveSheet()->getCell('G2')->getValue() === '08556369585', 'Export preserves account and phone as text');
    check($exported->getActiveSheet()->getHighestDataRow() === 4, 'Export includes all matching candidates');
    $exported->disconnectWorksheets();
    $roundTrip = $service->read(new UploadedFile($exportPath, 'export.xlsx', null, null, true));
    check(!array_filter($roundTrip, fn ($row) => $row['errors']) && $service->save($roundTrip)['skipped'] === 3, 'Export can be reimported without duplicate records');

    $template = $service->workbook([], true);
    check($template->getSheetCount() === 3 && $template->getSheetByName('Platform')->getCell('A2')->getValue() === '001', 'Template includes text account reference and instructions');
    check($template->getActiveSheet()->getStyle('G2')->getNumberFormat()->getFormatCode() === '@', 'Template phone column defaults to text');
    check(RecruitmentPlatforms::account('GMAIL') === '002' && RecruitmentPlatforms::account('PINTARNYA') === '010', 'Requested platform account mapping is available');
    $template->disconnectWorksheets();
    foreach (['Xls', 'Csv'] as $format) {
        $parsed = $service->read(fileFor($sample, $format));
        check(count($parsed) === 3 && !array_filter($parsed, fn ($row) => $row['errors']), $format.' import supports the same sample');
    }
    $dateSample = $sample;
    $dateSample[0][1] = ExcelDate::PHPToExcel(new DateTime('2026-10-01'));
    check($service->read(fileFor($dateSample))[0]['data']['call_date'] === '2026-10-01', 'Native Excel numeric dates are supported');
    $invalid = $sample;
    $invalid[1][1] = '31/02/2026';
    $invalid[2][6] = null;
    $invalidRows = $service->read(fileFor($invalid));
    check(count($invalidRows[1]['errors']) > 0 && count($invalidRows[2]['errors']) > 0, 'Invalid date and missing phone are reported per row');
    $countBeforeError = DB::table('applicants')->count();
    invalid(fn () => $service->save($invalidRows), 'Invalid batch cannot be partially imported');
    check(DB::table('applicants')->count() === $countBeforeError, 'Invalid batch leaves database intact');
    $duplicateFile = $service->read(fileFor([$sample[0], $sample[0]]));
    check($duplicateFile[1]['duplicate_line'] === 2 && $service->save($duplicateFile)['skipped'] === 2, 'Duplicate data within one file is detected');
    $accounts = $sample;
    $accounts[0][4] = 'CUSTOM-0005';
    check($service->read(fileFor($accounts))[0]['data']['account_number'] === 'CUSTOM-0005', 'Provided account number is preserved rather than forced to platform mapping');
    $manual = ['name' => 'Manual '.$suffix, 'division' => 'EXIM', 'phone' => '081234567890', 'source' => 'Pintarnya', 'stage' => 'Lamaran'];
    $modules->store(req($manual), 'applicants');
    $manualRecord = DB::table('applicants')->where('name', $manual['name'])->first();
    check($manualRecord->email === null && $manualRecord->vacancy_id === null && $manualRecord->account_number === '010', 'Manual candidate supports platform and Bagian without email or lowongan');
    $formulaFile = fileFor($sample);
    $formulaBook = IOFactory::load($formulaFile->getRealPath());
    $formulaBook->getActiveSheet()->setCellValue('C2', '=1+1');
    (new Xlsx($formulaBook))->save($formulaFile->getRealPath());
    $formulaBook->disconnectWorksheets();
    check(count($service->read($formulaFile)[0]['errors']) > 0, 'Formula cells are flagged without importing their results');

    foreach (['hrd_payroll', 'employee', 'owner'] as $role) {
        Auth::login(User::where('role', $role)->firstOrFail());
        try { $controller->index(); throw new RuntimeException('Unauthorized import allowed'); }
        catch (HttpException $exception) { check($exception->getStatusCode() === 403, $role.' cannot import candidate data'); }
        if ($role !== 'owner') {
            try { $controller->export(req(), $service); throw new RuntimeException('Unauthorized export allowed'); }
            catch (HttpException $exception) { check($exception->getStatusCode() === 403, $role.' cannot export candidate data'); }
        } else check($controller->template($service)->getStatusCode() === 200, 'Owner can download read-only candidate template');
    }
    echo "SUCCESS: $checks spreadsheet checks passed. All fixture data rolled back.".PHP_EOL;
} finally {
    $preview = req()->session()->get('applicant_import');
    if ($preview) Storage::disk('local')->delete($preview['path']);
    req()->session()->forget('applicant_import');
    DB::rollBack();
    foreach ($files as $path) if (is_file($path)) unlink($path);
}
