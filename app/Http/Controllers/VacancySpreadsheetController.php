<?php

namespace App\Http\Controllers;

use App\Services\VacancySpreadsheet;
use App\Support\Access;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class VacancySpreadsheetController extends Controller
{
    public function index()
    {
        abort_unless(Access::can('recruitment',true),403);
        return view('modules.vacancy-import');
    }

    public function preview(Request $request,VacancySpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment',true),403);
        $request->validate(['file'=>'required|file|mimes:xlsx,xls,csv,txt|max:5120']);
        $rows = $spreadsheet->read($request->file('file'));
        $token = (string)Str::uuid();
        $path = 'vacancy-imports/'.$token.'.json';
        abort_unless(Storage::disk('local')->put($path,json_encode($rows,JSON_THROW_ON_ERROR)),500,'Pratinjau gagal disimpan.');
        $previous = $request->session()->get('vacancy_import');
        if ($previous&&!empty($previous['path'])) Storage::disk('local')->delete($previous['path']);
        $request->session()->put('vacancy_import',['token'=>$token,'path'=>$path,'user_id'=>auth()->id(),'expires_at'=>time()+3600]);
        return redirect()->route('vacancies.import.review',$token);
    }

    private function rows(Request $request,string $token): array
    {
        $preview = $request->session()->get('vacancy_import');
        if (!$preview||!hash_equals($preview['token'],$token)||$preview['user_id']!==auth()->id()) abort(404);
        if ($preview['expires_at']<time()||!Storage::disk('local')->exists($preview['path'])) {
            Storage::disk('local')->delete($preview['path']);
            $request->session()->forget('vacancy_import');
            throw new HttpResponseException(redirect()->route('vacancies.import')->withErrors(['file'=>'Pratinjau sudah kedaluwarsa. Silakan unggah file kembali.']));
        }
        return json_decode(Storage::disk('local')->get($preview['path']),true,flags:JSON_THROW_ON_ERROR);
    }

    public function review(Request $request,string $token,VacancySpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment',true),403);
        $rows = $spreadsheet->annotate($this->rows($request,$token));
        $errorCount = count(array_filter($rows,fn($row)=>$row['errors']));
        $duplicates = count(array_filter($rows,fn($row)=>$row['existing_id']||$row['duplicate_line']));
        $newStructureRows = count(array_filter($rows,fn($row)=>!$row['errors']&&($row['missing_department']||$row['missing_position'])));
        return view('modules.vacancy-import',compact('rows','token','errorCount','duplicates','newStructureRows','spreadsheet'));
    }

    public function store(Request $request,string $token,VacancySpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment',true),403);
        $request->validate(['create_structure'=>'nullable|boolean','update_existing'=>'nullable|boolean']);
        $counts = $spreadsheet->save($this->rows($request,$token),$request->boolean('create_structure'),$request->boolean('update_existing'));
        Storage::disk('local')->delete($request->session()->get('vacancy_import.path'));
        $request->session()->forget('vacancy_import');
        return redirect()->route('modules.index','vacancies')->with('success','Import selesai: '.$counts['added'].' lowongan baru, '.$counts['updated'].' diperbarui, '.$counts['skipped'].' dilewati. Departemen baru: '.$counts['departments'].', jabatan baru: '.$counts['positions'].'.');
    }

    public function template(VacancySpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment'),403);
        return response()->streamDownload(function()use($spreadsheet){
            $workbook = $spreadsheet->template();
            try { (new Xlsx($workbook))->save('php://output'); }
            finally { $workbook->disconnectWorksheets(); }
        },'template-lowongan.xlsx',['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
