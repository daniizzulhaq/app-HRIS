<?php

// Spreadsheet fixtures are temporary; all database changes are rolled back.
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app('view')->share('errors',new Illuminate\Support\ViewErrorBag());

use App\Http\Controllers\ModuleController;
use App\Http\Controllers\VacancySpreadsheetController;
use App\Models\User;
use App\Services\VacancySpreadsheet;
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
use Symfony\Component\HttpKernel\Exception\HttpException;

$checks=0;$files=[];
function check(bool $condition,string $message):void {
    global $checks;
    if(!$condition)throw new RuntimeException('FAIL: '.$message);
    $checks++;echo 'PASS: '.$message.PHP_EOL;
}
function req(array $data=[]):Request {
    $request=Request::create('/recruitment/vacancies/import','POST',$data);
    $request->setLaravelSession(app('session')->driver());app()->instance('request',$request);return $request;
}
function fileFor(array $rows,string $format='Xlsx',?array $headers=null):UploadedFile {
    global $files;
    $path=sys_get_temp_dir().'/peopleos-vacancies-'.uniqid().'.'.strtolower($format);$files[]=$path;
    $book=new Spreadsheet;$sheet=$book->getActiveSheet();$sheet->fromArray($headers??VacancySpreadsheet::HEADERS,null,'A1');
    foreach($rows as $index=>$row)foreach($row as $column=>$value)if($value!==null)$sheet->setCellValueExplicit([$column+1,$index+2],$value,is_int($value)||is_float($value)?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
    IOFactory::createWriter($book,$format)->save($path);$book->disconnectWorksheets();
    return new UploadedFile($path,basename($path),null,null,true);
}
function invalid(callable $action,string $message):void {
    try{$action();throw new RuntimeException('FAIL: '.$message);}catch(ValidationException $exception){check(true,$message);}
}

DB::beginTransaction();
try {
    Auth::login(User::where('role','hrd_legal')->firstOrFail());
    $service=app(VacancySpreadsheet::class);$controller=app(VacancySpreadsheetController::class);$modules=app(ModuleController::class);
    $suffix=uniqid();$stamp=['created_at'=>now(),'updated_at'=>now()];
    $departmentName='Vacancy Department '.$suffix;$departmentCode='V-'.$suffix;
    $department=DB::table('departments')->insertGetId(['name'=>$departmentName,'code'=>$departmentCode]+$stamp);
    $position=DB::table('positions')->insertGetId(['name'=>'Auditor','department_id'=>$department,'level'=>2]+$stamp);
    $newDepartment='Vacancy New '.$suffix;
    $sample=[
        [1,'Auditor '.$suffix,$departmentCode,'Auditor',2,'31/12/2026','DIBUKA','Audit finance'],
        [2,'Admin '.$suffix,strtolower($departmentName),null,1,ExcelDate::PHPToExcel(new DateTime('2026-12-30')),'Ditutup',"Administrative work\nOffice documents"],
        [3,'Quality '.$suffix,$newDepartment,'Quality Officer',3,'31 Desember 2026','Dibuka','Quality assurance'],
    ];
    $file=fileFor($sample);$rows=$service->read($file);
    check(count($rows)===3&&!array_filter($rows,fn($row)=>$row['errors']),'Vacancy sample validates with textual and Excel dates');
    check($rows[0]['department_id']===$department&&$rows[0]['position_id']===$position,'Department code and matching position are resolved');
    check($rows[1]['department_id']===$department&&$rows[1]['position_id']===null,'Department names match without case sensitivity and position is optional');
    check($rows[2]['missing_department']&&$rows[2]['missing_position'],'New department and position are flagged for review');
    $before=DB::table('vacancies')->count();
    invalid(fn()=>$service->save($rows),'New structure requires explicit import checkbox');
    check(DB::table('vacancies')->count()===$before&&!DB::table('departments')->where('name',$newDepartment)->exists(),'Declining new structure leaves every table unchanged');
    $upload=req();$upload->files->set('file',$file);$controller->preview($upload,$service);
    $token=$upload->session()->get('vacancy_import.token');
    check(DB::table('vacancies')->count()===$before,'Upload and preview do not save vacancies');
    $html=$controller->review(req(),$token,$service)->render();
    check(str_contains($html,'Tambahkan departemen/jabatan baru')&&str_contains($html,$newDepartment),'Preview shows names and explicit new-structure control');
    $controller->store(req(['create_structure'=>1]),$token,$service);
    check(DB::table('vacancies')->count()===$before+3,'Confirmed import adds three vacancies');
    $first=DB::table('vacancies')->where('title','Auditor '.$suffix)->first();
    $new=DB::table('vacancies')->where('title','Quality '.$suffix)->first();
    check($first->department_id===$department&&$first->position_id===$position&&$first->status==='Dibuka','Saved vacancy retains existing department, position and normalized status');
    $newPosition=DB::table('positions')->find($new->position_id);
    check($newPosition->department_id===$new->department_id&&$newPosition->name==='Quality Officer'&&$newPosition->level===1,'New position is created only in the requested department');
    $newDept=DB::table('departments')->find($new->department_id);
    check($newDept->name===$newDepartment&&str_starts_with($newDept->code,'IMP-'),'New department keeps spreadsheet name and gets a unique code');
    check(!req()->session()->has('vacancy_import'),'Successful import consumes its own preview token');
    try{$controller->review(req(),$token,$service);throw new RuntimeException('Used token accepted');}catch(HttpException $exception){check($exception->getStatusCode()===404,'Consumed preview cannot be reused');}
    $counts=$service->save($service->read($file));
    check($counts===['added'=>0,'updated'=>0,'skipped'=>3,'departments'=>0,'positions'=>0],'Repeated import skips existing vacancies and does not recreate structure');
    $candidate=DB::table('applicants')->insertGetId(['name'=>'Linked '.$suffix,'vacancy_id'=>$first->id,'phone'=>'08123456789','stage'=>'Lamaran']+$stamp);
    $changed=$sample;$changed[0][4]=4;$changed[0][6]='Ditutup';$changed[0][7]='Updated qualifications';
    $counts=$service->save($service->read(fileFor($changed)),false,true);
    $updated=DB::table('vacancies')->find($first->id);
    check($counts['updated']===3&&(int)$updated->slots===4&&$updated->status==='Ditutup','Explicit update mode updates matching vacancy content');
    check(DB::table('applicants')->find($candidate)->vacancy_id===$first->id,'Vacancy updates preserve linked candidates');
    $payload=['title'=>$updated->title.' Edited','department_id'=>$updated->department_id,'position_id'=>$updated->position_id,'slots'=>4,'deadline'=>$updated->deadline,'status'=>'Ditutup','description'=>'Manual edit'];
    $modules->update(req($payload),'vacancies',$first->id);
    $edited=$changed;$edited[0][1]=$payload['title'];
    check($service->save($service->read(fileFor($edited)))['skipped']===3,'Manual vacancy edits keep import duplicate protection consistent');
    $list=$modules->index(req(['q'=>$suffix]),'vacancies')->render();
    check(str_contains($list,'Lowongan dari spreadsheet')&&str_contains($list,'Import data'),'Vacancy list exposes template and import');
    check(str_contains($modules->create('vacancies')->render(),'import dari spreadsheet'),'Manual vacancy form links to bulk import');

    $bad=$sample;$bad[0][4]=0;$bad[1][5]='31/02/2026';$bad[2][6]='Invalid status';
    $badRows=$service->read(fileFor($bad));
    check(count(array_filter($badRows,fn($row)=>$row['errors']))===3,'Invalid slots, dates and status are reported per row');
    $countBeforeError=DB::table('vacancies')->count();
    invalid(fn()=>$service->save($badRows,true),'Invalid batch cannot partially create vacancies or structure');
    check(DB::table('vacancies')->count()===$countBeforeError,'Invalid batch leaves all vacancies intact');
    $duplicate=$service->read(fileFor([$sample[1],$sample[1]]));
    check($duplicate[1]['duplicate_line']===2,'Repeated row within the same file is identified');
    foreach(['Xls','Csv'] as $format)check(count($service->read(fileFor($sample,$format)))===3,$format.' supports vacancy import');
    $headers=['Deskripsi','Status','Deadline','Jumlah','Bagian','Lowongan'];
    $aliases=$service->read(fileFor([['Alias description','Dibuka','2026-12-31',1,$departmentCode,'Alias '.$suffix]],'Xlsx',$headers));
    check(!$aliases[0]['errors']&&$aliases[0]['data']['position']===null,'Reordered aliases work without NO and position columns');
    $formula=fileFor($sample);$book=IOFactory::load($formula->getRealPath());$book->getActiveSheet()->setCellValue('B2','=1+1');IOFactory::createWriter($book,'Xlsx')->save($formula->getRealPath());$book->disconnectWorksheets();
    check(count($service->read($formula)[0]['errors'])>0,'Formula values are rejected without evaluation');
    $formatted=fileFor([$sample[0]]);$book=IOFactory::load($formatted->getRealPath());$book->getActiveSheet()->setCellValue('E2',1000);$book->getActiveSheet()->getStyle('E2')->getNumberFormat()->setFormatCode('#,##0');IOFactory::createWriter($book,'Xlsx')->save($formatted->getRealPath());$book->disconnectWorksheets();
    check($service->read($formatted)[0]['data']['slots']===1000,'Formatted numeric counts use actual cell value');
    $template=$service->template();
    check($template->getSheetCount()===4&&$template->getSheetByName('Departemen')&&$template->getSheetByName('Jabatan'),'Template includes current department and position reference sheets');
    check($template->getActiveSheet()->rangeToArray('A1:H1')[0]===VacancySpreadsheet::HEADERS,'Template contains vacancy headers');$template->disconnectWorksheets();
    $response=$controller->template($service);ob_start();$response->sendContent();$binary=ob_get_clean();
    check(str_starts_with($binary,'PK'),'Template download returns a valid Excel archive');
    $other=DB::table('departments')->insertGetId(['name'=>'Other '.$suffix,'code'=>'OTHER-'.$suffix]+$stamp);
    DB::table('positions')->insert(['name'=>'Other-only position','department_id'=>$other,'level'=>1]+$stamp);
    $mismatch=$sample;$mismatch[0][3]='Other-only position';
    $mismatchRows=$service->read(fileFor($mismatch));
    check($mismatchRows[0]['missing_position']&&$mismatchRows[0]['position_id']===null,'Import never links a position from the wrong department');
    invalid(fn()=>$service->save($mismatchRows),'Cross-department position requires an explicit new-position choice');

    foreach(['hrd_payroll','employee','owner'] as $role){
        Auth::login(User::where('role',$role)->firstOrFail());
        try{$controller->index();throw new RuntimeException('Unauthorized import allowed');}catch(HttpException $exception){check($exception->getStatusCode()===403,$role.' cannot import vacancies');}
        if($role==='owner')check($controller->template($service)->getStatusCode()===200,'Owner may download read-only vacancy template');
        else{try{$controller->template($service);throw new RuntimeException('Unauthorized template allowed');}catch(HttpException $exception){check($exception->getStatusCode()===403,$role.' cannot download recruitment data');}}
    }
    echo "SUCCESS: $checks vacancy spreadsheet checks passed. All fixture data rolled back.".PHP_EOL;
} finally {
    $preview=req()->session()->get('vacancy_import');if($preview)Storage::disk('local')->delete($preview['path']);req()->session()->forget('vacancy_import');
    DB::rollBack();foreach($files as $path)if(is_file($path))unlink($path);
}
