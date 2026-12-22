<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\RecruitmentReport;
use Carbon\CarbonImmutable;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++; echo 'PASS: '.$message.PHP_EOL;
}

$rows = [];
$add = function (int $n, string $division, ?string $source, int $day, ?string $attendance, ?string $followUp = null, ?string $decision = null) use (&$rows) {
    for ($i = 0; $i < $n; $i++) $rows[] = ['division' => $division, 'source' => $source, 'call_date' => sprintf('2026-11-%02d', $day), 'attendance' => $attendance, 'follow_up_at' => $followUp, 'decision' => $decision];
};
$add(6, 'Admin Gudang', 'Pintarnya', 5, 'TIDAK');
$add(10, 'Admin Gudang', 'Glints', 7, 'HADIR');
$add(1, 'Driver', 'Direct', 23, 'HADIR', '2026-11-25', 'Diterima');
$add(1, 'QC', 'LinkedIn', 12, 'TIDAK');
$add(4, 'Produksi', 'Referensi karyawan', 2, 'HADIR', null, 'Diterima');

$service = new RecruitmentReport;
$data = $service->fromCandidates($rows);
$workbook = $service->build('Periode November 2026', $data, 'PT Test');
check($workbook->getSheetNames() === ['REPORT', 'KEHADIRAN', 'PRODUKSI'], 'Workbook has the three sheets of the company report');
$report = $workbook->getSheetByName('REPORT');
check($report->getCell('B1')->getValue() === 'Periode November 2026', 'Report shows the period');
check($report->getCell('C4')->getValue() === 'PINTARNYA' && $report->getCell('I4')->getValue() === 'WEBMAIL' && $report->getCell('J4')->getValue() === 'LINKEDIN', 'Fixed channels come first, extra channels follow');
check($report->getCell('B5')->getValue() === 'ADMIN GUDANG' && $report->getCell('C5')->getValue() === 6 && $report->getCell('F5')->getValue() === 10, 'Applicants are counted per position and channel');
check($report->getCell('K5')->getCalculatedValue() == 16 && $report->getCell('L5')->getValue() === 10 && $report->getCell('M5')->getValue() === 6, 'Total and attendance per position');
check($report->getCell('B6')->getValue() === 'DRIVER' && $report->getCell('P6')->getValue() === 1 && $report->getCell('R6')->getValue() === 1, 'Follow-up interview and acceptance counted');
check(!in_array('PRODUKSI', array_column($report->toArray(), 1), true), 'Production is reported on its own sheet');
check(round($report->getCell('T8')->getCalculatedValue(), 4) == round(11 / 18, 4), 'Total attendance percentage uses formulas');
$attendance = $workbook->getSheetByName('KEHADIRAN');
check($attendance->getCell('B4')->getValue() === 2 && $attendance->getCell('A8')->getValue() === 'PRODUKSI', 'Attendance sheet lists call days and includes production');
$production = $workbook->getSheetByName('PRODUKSI');
check($production->getCell('B6')->getValue() === 'REFERENSI KARYAWAN' && $production->getCell('G6')->getValue() === 4, 'Production sheet groups by channel');

// Import: the exported layout reads back to the same data, including the period.
$file = tempnam(sys_get_temp_dir(), 'rr').'.xlsx';
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook))->save($file);
$preview = $service->read(new Illuminate\Http\UploadedFile($file, 'laporan.xlsx', null, null, true));
check($preview['period'] === '2026-11-01' && !$preview['errors'], 'Import reads the period from the sheet');
check(json_encode($preview['data']) === json_encode($data), 'Exported report imports back without changes');
check($service->read(new Illuminate\Http\UploadedFile($file, 'laporan.xlsx', null, null, true), CarbonImmutable::create(2026, 12, 1))['period'] === '2026-12-01', 'Chosen month overrides the period text');
$production->setCellValue('E6', 'abc');
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook))->save($file);
check(str_contains(implode(' ', $service->read(new Illuminate\Http\UploadedFile($file, 'laporan.xlsx', null, null, true))['errors']), 'PRODUKSI E6'), 'Non-numeric cells are reported with their sheet and cell');
try { app(App\Services\VacancySpreadsheet::class)->read(new Illuminate\Http\UploadedFile($file, 'laporan.xlsx', null, null, true)); check(false, 'Vacancy import rejects the report'); }
catch (Illuminate\Validation\ValidationException $exception) { check($exception->errors()['file'][0] === RecruitmentReport::WRONG_IMPORT, 'Vacancy import points to the recruitment report page'); }
unlink($file);
echo $checks.' checks passed'.PHP_EOL;
