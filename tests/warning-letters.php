<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors', new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\ModuleController;
use App\Http\Controllers\ReportController;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

$checks=0;
function check(bool $condition,string $message):void {
    global $checks;
    if(!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++;echo 'PASS: '.$message.PHP_EOL;
}
function req(array $data=[]):Request {
    $request=Request::create('/data/warnings','POST',$data);
    $request->setLaravelSession(app('session')->driver());app()->instance('request',$request);return $request;
}
function denied(callable $action,string $message):void {
    try{$action();throw new RuntimeException('FAIL: '.$message);}catch(ValidationException|HttpException $exception){check(true,$message);}
}
DB::beginTransaction();
try {
    $legal=User::where('role','hrd_legal')->firstOrFail();
    Auth::login($legal);
    $modules=app(ModuleController::class);
    $number='TEST-SP-'.uniqid();
    $data=['employee_id'=>Employee::value('id'),'number'=>$number,'type'=>'Surat peringatan 1','date'=>'2026-12-04','subject'=>'Integration test','body'=>'Surat untuk {nama}, {jabatan}, {departemen}.','signer'=>'Test Legal','status'=>'Draft','deduction_amount'=>150000,'payroll_month'=>'2034-02'];
    $before=DB::table('payroll_adjustments')->count();
    $modules->store(req($data),'warnings');
    $letter=DB::table('disciplinary_letters')->where('number',$number)->first();
    check($letter && $letter->payroll_adjustment_id===null && DB::table('payroll_adjustments')->count()===$before,'Draft SP is archived without creating deduction');
    $data['status']='Diterbitkan';
    $modules->update(req($data),'warnings',$letter->id);
    $letter=DB::table('disciplinary_letters')->find($letter->id);
    $adjustment=DB::table('payroll_adjustments')->find($letter->payroll_adjustment_id);
    check($adjustment->type==='Potongan' && (float)$adjustment->amount===150000.0 && $adjustment->month==='2034-02','Issued SP creates the requested amount in chosen payroll month');
    $id=$adjustment->id;
    $modules->update(req($data),'warnings',$letter->id);
    check(DB::table('payroll_adjustments')->count()===$before+1 && DB::table('disciplinary_letters')->find($letter->id)->payroll_adjustment_id===$id,'Saving issued SP again cannot duplicate deduction');
    $data['deduction_amount']=200000;
    $modules->update(req($data),'warnings',$letter->id);
    check((float)DB::table('payroll_adjustments')->find($id)->amount===200000.0,'Editing an unlocked SP updates the same deduction');
    $data['payroll_month']='2034-03';
    $modules->update(req($data),'warnings',$letter->id);
    check(DB::table('payroll_adjustments')->find($id)->month==='2034-03','SP deduction can move to another draft payroll month');
    check(DB::table('notifications')->where('url','/data/adjustments/'.$id)->exists(),'Payroll staff is notified about the SP deduction');
    PayrollPeriod::where('month','2034-03')->update(['status'=>'Disetujui']);
    denied(fn()=>$modules->update(req(array_replace($data,['deduction_amount'=>250000])),'warnings',$letter->id),'Locked payroll rejects deduction changes');
    check((float)DB::table('disciplinary_letters')->find($letter->id)->deduction_amount===200000.0 && (float)DB::table('payroll_adjustments')->find($id)->amount===200000.0,'Failed edit rolls back both surat and deduction');
    denied(fn()=>$modules->update(req(array_replace($data,['status'=>'Dibatalkan'])),'warnings',$letter->id),'Locked payroll rejects canceling its deduction');
    denied(fn()=>$modules->update(req(array_replace($data,['status'=>'Draft'])),'warnings',$letter->id),'Issued SP cannot silently return to draft');
    $pdf=$modules->warning($letter->id);
    check(str_starts_with($pdf->getContent(),'%PDF'),'SP downloads as a valid employee letter PDF');
    $html=$modules->show('warnings',$letter->id)->render();
    check(str_contains($html,'Unduh surat PDF') && !str_contains($html,'Hapus data'),'Disciplinary letter is archived with PDF and no delete action');
    $report=app(ReportController::class)->index(req(['type'=>'warnings','from'=>'2026-12-01','to'=>'2026-12-31']));
    check($report->getData()['rows']->contains(fn($row)=>$row[0]===$number),'Warning letter appears in reports and analytics');
    Auth::login(User::where('role','hrd_payroll')->firstOrFail());
    denied(fn()=>$modules->update(req(['amount'=>1]),'adjustments',$id),'Payroll cannot bypass SP source by editing linked adjustment');
    denied(fn()=>$modules->destroy('adjustments',$id),'Payroll cannot delete a linked SP deduction');
    denied(fn()=>$modules->store(req($data),'warnings'),'Payroll cannot issue a legal SP');
    Auth::login($legal);
    PayrollPeriod::where('month','2034-03')->update(['status'=>'Draft']);
    $data['status']='Dibatalkan';
    $modules->update(req($data),'warnings',$letter->id);
    check(DB::table('disciplinary_letters')->find($letter->id)->payroll_adjustment_id===null && !DB::table('payroll_adjustments')->where('id',$id)->exists(),'Canceling SP on draft payroll removes active deduction while retaining letter');
    denied(fn()=>$modules->destroy('warnings',$letter->id),'Historical warning cannot be deleted');
    $teguran=array_replace($data,['number'=>'TEST-TEGURAN-'.uniqid(),'type'=>'Surat teguran 2','status'=>'Diterbitkan','deduction_amount'=>0,'payroll_month'=>null]);
    $modules->store(req($teguran),'warnings');
    check(DB::table('disciplinary_letters')->where('number',$teguran['number'])->whereNull('payroll_adjustment_id')->exists(),'Surat teguran is archived without salary deduction');
    denied(fn()=>$modules->store(req(array_replace($teguran,['number'=>'TEST-BAD-'.uniqid(),'deduction_amount'=>100000,'payroll_month'=>'2034-04'])),'warnings'),'Surat teguran cannot carry SP deduction');
    denied(fn()=>$modules->store(req(array_replace($data,['number'=>'TEST-NOMONTH-'.uniqid(),'payroll_month'=>null])),'warnings'),'Positive SP amount requires payroll month');
    foreach(['Izin Genset','TKA','Bipartit'] as $type) check(isset(config('modules.legal.fields.type.options')[$type]),$type.' is available in legal archive');
    check(isset(config('modules.compliance.fields.type.options')['Laporan TKA']) && isset(config('modules.compliance.fields.type.options')['Laporan Bipartit']),'TKA and Bipartit are also available in government administration');
    echo "SUCCESS: $checks warning letter checks passed. All fixture data rolled back.".PHP_EOL;
} finally {DB::rollBack();}
