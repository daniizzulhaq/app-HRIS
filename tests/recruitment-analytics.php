<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\ReportController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++; echo 'PASS: '.$message.PHP_EOL;
}
function req(): Request {
    $request = Request::create('/reports','GET',['type'=>'recruitment','from'=>'2088-10-01','to'=>'2088-10-31']);
    $request->setLaravelSession(app('session')->driver()); app()->instance('request',$request); return $request;
}
DB::beginTransaction();
try {
    Auth::login(User::where('role','hrd_legal')->firstOrFail());
    $controller = app(ReportController::class);
    $before = $controller->index(req())->getData()['recruitmentAnalytics'];
    for ($i=0;$i<24;$i++) DB::table('applicants')->insert([
        'name'=>'Analytics Test '.uniqid(), 'phone'=>'085715866349', 'source'=>$i===0?'Glints':($i===1?'JobStreet':null),
        'division'=>'AUDIT', 'call_date'=>'2088-10-01', 'attendance'=>$i<2?'HADIR':($i===2?'TIDAK':null),
        'decision'=>$i===0?'Diterima':($i===1?'Ditolak':null), 'stage'=>'Interview', 'created_at'=>now(),'updated_at'=>now(),
    ]);
    $view = $controller->index(req()); $analytics = $view->getData()['recruitmentAnalytics'];
    foreach (['total'=>24,'present'=>2,'absent'=>1,'accepted'=>1,'rejected'=>1,'pending'=>22] as $key=>$increase) check($analytics[$key] === $before[$key]+$increase,'Recruitment summary correctly counts '.$key);
    check($analytics['chart']['values']->sum() === $analytics['total'], 'Chart groups every candidate instead of limiting to first 20');
    check($analytics['chart']['values']->max() >= 22 && $analytics['chart']['values']->max() < 100000, 'Chart counts platforms rather than treating phone numbers as values');
    $html=$view->render();
    check(str_contains($html,'Kandidat per platform') && str_contains($html,'Belum ada keputusan'), 'Report renders platform chart and selection summary');
    check(str_contains($html,'NOMOR TLP') && str_contains($html,'DITERIMA/TIDAK'), 'Detailed report retains spreadsheet columns');
    foreach (['xlsx','pdf'] as $format) {
        $request=req(); $request->merge(['type'=>'recruitment','from'=>'2088-10-01','to'=>'2088-10-31']);
        $response=$controller->export($request,$format);
        if ($format==='xlsx') { ob_start();$response->sendContent();$bytes=ob_get_clean();check(str_starts_with($bytes,'PK'),'Recruitment report exports valid Excel'); }
        else check(str_starts_with($response->getContent(),'%PDF'),'Recruitment report exports valid PDF');
    }
    echo "SUCCESS: $checks recruitment analytics checks passed. All fixture data rolled back.".PHP_EOL;
} finally { DB::rollBack(); }
