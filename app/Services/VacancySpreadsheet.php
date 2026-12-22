<?php

namespace App\Services;

use App\Support\SpreadsheetDate;
use App\Support\VacancyData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class VacancySpreadsheet
{
    public const HEADERS = ['NO','NAMA LOWONGAN','DEPARTEMEN','POSISI/JABATAN','JUMLAH KEBUTUHAN','BATAS LAMARAN','STATUS','DESKRIPSI & KUALIFIKASI'];
    public const FIELDS = ['sequence','title','department','position','slots','deadline','status','description'];
    public const MAX_ROWS = 2000;
    private const ALIASES = [
        'NO'=>'sequence','NOMOR'=>'sequence', 'NAMALOWONGAN'=>'title','JUDULLOWONGAN'=>'title','LOWONGAN'=>'title',
        'DEPARTEMEN'=>'department','BAGIAN'=>'department', 'POSISIJABATAN'=>'position','POSISI'=>'position','JABATAN'=>'position',
        'JUMLAHKEBUTUHAN'=>'slots','KEBUTUHAN'=>'slots','JUMLAH'=>'slots', 'BATASLAMARAN'=>'deadline','DEADLINE'=>'deadline','TANGGALPENUTUPAN'=>'deadline',
        'STATUS'=>'status', 'DESKRIPSIKUALIFIKASI'=>'description','DESKRIPSI'=>'description',
    ];

    public function read(UploadedFile $file): array
    {
        try {
            $type = IOFactory::identify($file->getRealPath(),['Xlsx','Xls','Csv']);
            $reader = IOFactory::createReader($type);
            foreach ($reader->listWorksheetInfo($file->getRealPath()) as $info) {
                if ($info['totalRows'] > self::MAX_ROWS+20 || $info['totalColumns'] > 64) {
                    throw ValidationException::withMessages(['file'=>'Maksimal 2.000 baris data dan 64 kolom per sheet.']);
                }
            }
            $reader->setReadDataOnly(false)->setReadEmptyCells(false);
            $workbook = $reader->load($file->getRealPath());
        } catch (ValidationException $exception) { throw $exception; }
        catch (\Throwable $exception) {
            throw ValidationException::withMessages(['file'=>'File tidak dapat dibaca. Gunakan Excel (.xlsx/.xls) atau CSV.']);
        }
        try {
            $sheet = null;
            $required = ['title','department','slots','deadline','status','description'];
            foreach ($workbook->getAllSheets() as $candidate) {
                for ($line=1;$line<=min(20,$candidate->getHighestDataRow());$line++) {
                    $columns = [];
                    $repeated = false;
                    for ($column=1;$column<=64;$column++) {
                        $cell = $candidate->getCell([$column,$line]);
                        if ($cell->getDataType()===DataType::TYPE_FORMULA) continue;
                        $heading = preg_replace('/[^A-Z0-9]/','',strtoupper((string)$cell->getValue()));
                        if ($field = self::ALIASES[$heading] ?? null) {
                            if (isset($columns[$field])) $repeated = true;
                            $columns[$field] = $column;
                        }
                    }
                    if (!array_diff($required,array_keys($columns))) {
                        if ($repeated) throw ValidationException::withMessages(['file'=>'Ada judul kolom yang berulang. Setiap kolom harus muncul satu kali.']);
                        $sheet = $candidate;
                        $headerRow = $line;
                        break 2;
                    }
                }
            }
            if (!$sheet && \App\Services\RecruitmentReport::looksLikeReport($workbook)) throw ValidationException::withMessages(['file' => \App\Services\RecruitmentReport::WRONG_IMPORT]);
            if (!$sheet) throw ValidationException::withMessages(['file'=>'Judul kolom belum sesuai. Gunakan template lowongan; NO dan POSISI/JABATAN boleh tidak disertakan.']);
            $rows = [];
            $rules = ['department'=>'required|string|max:255','position'=>'nullable|string|max:255'];
            foreach (['title','slots','deadline','status','description'] as $field) $rules[$field] = config('modules.vacancies.fields.'.$field.'.rules');
            for ($line=$headerRow+1;$line<=$sheet->getHighestDataRow();$line++) {
                $values = array_fill_keys(self::FIELDS,null);
                $errors = [];
                foreach ($columns as $field=>$column) {
                    $cell = $sheet->getCell([$column,$line]);
                    if ($cell->getDataType()===DataType::TYPE_FORMULA) {
                        $errors[] = self::HEADERS[array_search($field,self::FIELDS)].' berisi rumus. Salin sebagai nilai terlebih dahulu.';
                    } else {
                        $values[$field] = in_array($field,['deadline','slots']) ? $cell->getValue() : trim($cell->getFormattedValue());
                        if ($values[$field]==='') $values[$field] = null;
                    }
                }
                $data = array_diff_key($values,['sequence'=>true]);
                if (!$errors && !array_filter($data,fn($value)=>$value!==null&&$value!=='')) continue;
                if (count($rows)>=self::MAX_ROWS) throw ValidationException::withMessages(['file'=>'Maksimal 2.000 lowongan per import.']);
                try { $data['deadline'] = SpreadsheetDate::parse($data['deadline']); }
                catch (\InvalidArgumentException $exception) { $errors[]='BATAS LAMARAN: '.$exception->getMessage(); $data['deadline']=null; }
                $data['status'] = match (mb_strtolower(trim((string)$data['status']))) { 'dibuka'=>'Dibuka','ditutup'=>'Ditutup',default=>$data['status'] };
                $validator = Validator::make($data,$rules,[],array_combine(self::FIELDS,self::HEADERS));
                $errors = [...$errors,...$validator->errors()->all()];
                if (!$errors) $data['slots'] = (int)$data['slots'];
                $rows[] = ['line'=>$line,'sequence'=>$values['sequence'],'data'=>$data,'base_errors'=>$errors];
            }
            if (!$rows) throw ValidationException::withMessages(['file'=>'File belum berisi data lowongan.']);
            return $this->annotate($rows);
        } finally { $workbook->disconnectWorksheets(); }
    }

    private function masters(bool $lock=false): array
    {
        $departments = DB::table('departments')->orderBy('id');
        $positions = DB::table('positions')->orderBy('id');
        $vacancies = DB::table('vacancies')->orderBy('id');
        if ($lock) { $departments->lockForUpdate(); $positions->lockForUpdate(); $vacancies->lockForUpdate(); }
        $existing = [];
        foreach ($vacancies->get() as $vacancy) $existing[VacancyData::fingerprint((array)$vacancy)][] = $vacancy->id;
        return ['departments'=>$departments->get()->all(),'positions'=>$positions->get()->all(),'existing'=>$existing];
    }

    private function resolve(array $row,array $masters): array
    {
        $row['errors'] = $row['base_errors'];
        $row['department_id'] = $row['position_id'] = $row['existing_id'] = null;
        $row['missing_department'] = $row['missing_position'] = false;
        $department = VacancyData::text($row['data']['department']);
        $matches = array_values(array_filter($masters['departments'],fn($item)=>VacancyData::text($item->name)===$department||VacancyData::text($item->code)===$department));
        if (count($matches)>1) $row['errors'][]='Departemen cocok ke lebih dari satu data. Gunakan nama atau kode yang unik.';
        elseif ($matches) $row['department_id'] = $matches[0]->id;
        else $row['missing_department'] = true;
        $position = VacancyData::text($row['data']['position']);
        if ($position!=='') {
            $matches = array_values(array_filter($masters['positions'],fn($item)=>(int)$item->department_id===(int)$row['department_id']&&VacancyData::text($item->name)===$position));
            if (count($matches)>1) $row['errors'][]='Ada beberapa jabatan dengan nama yang sama dalam departemen ini. Rapikan data jabatan sebelum import.';
            elseif ($matches) $row['position_id'] = $matches[0]->id;
            else $row['missing_position'] = true;
        }
        if (!$row['missing_department']&&!$row['missing_position']&&!$row['errors']) {
            $key = VacancyData::fingerprint($row['data']+['department_id'=>$row['department_id'],'position_id'=>$row['position_id']]);
            $matches = $masters['existing'][$key] ?? [];
            if (count($matches)>1) $row['errors'][]='Ada beberapa lowongan dengan nama, departemen, jabatan, dan batas lamaran yang sama. Periksa data sebelum import.';
            elseif ($matches) $row['existing_id']=$matches[0];
        }
        return $row;
    }

    public function annotate(array $rows): array
    {
        $masters = $this->masters();
        $seen = [];
        foreach ($rows as &$row) {
            $row = $this->resolve($row,$masters);
            $key = json_encode([VacancyData::text($row['data']['title']),$row['department_id']??VacancyData::text($row['data']['department']),$row['position_id']??VacancyData::text($row['data']['position']),$row['data']['deadline']]);
            $row['duplicate_line'] = $seen[$key] ?? null;
            if (!$row['errors']) $seen[$key] ??= $row['line'];
        }
        unset($row);
        return $rows;
    }

    public function save(array $rows,bool $createStructure=false,bool $updateExisting=false): array
    {
        return DB::transaction(function() use($rows,$createStructure,$updateExisting) {
            $masters = $this->masters(true);
            $rows = array_map(fn($row)=>$this->resolve($row,$masters),$rows);
            if (array_filter($rows,fn($row)=>$row['errors'])) throw ValidationException::withMessages(['file'=>'Perbaiki semua baris bermasalah lalu unggah ulang. Belum ada data yang disimpan.']);
            if (!$createStructure&&array_filter($rows,fn($row)=>$row['missing_department']||$row['missing_position'])) {
                throw ValidationException::withMessages(['create_structure'=>'Ada departemen/jabatan baru. Centang pilihan penambahan data baru atau perbaiki nama pada spreadsheet.']);
            }
            $counts = ['added'=>0,'updated'=>0,'skipped'=>0,'departments'=>0,'positions'=>0];
            $seen = [];
            foreach ($rows as $row) {
                $row = $this->resolve($row,$masters);
                if ($row['missing_department']) {
                    $id = DB::table('departments')->insertGetId(['name'=>$row['data']['department'],'code'=>'IMP-'.strtoupper(Str::random(12)),'created_at'=>now(),'updated_at'=>now()]);
                    $masters['departments'][] = DB::table('departments')->find($id);
                    $counts['departments']++;
                    Activity::log('Menambahkan melalui import lowongan','Departemen',$id);
                    $row = $this->resolve($row,$masters);
                }
                if ($row['missing_position']) {
                    $id = DB::table('positions')->insertGetId(['name'=>$row['data']['position'],'department_id'=>$row['department_id'],'level'=>1,'created_at'=>now(),'updated_at'=>now()]);
                    $masters['positions'][] = DB::table('positions')->find($id);
                    $counts['positions']++;
                    Activity::log('Menambahkan melalui import lowongan','Jabatan',$id);
                    $row = $this->resolve($row,$masters);
                }
                $data = array_diff_key($row['data'],['department'=>true,'position'=>true])+['department_id'=>$row['department_id'],'position_id'=>$row['position_id']];
                $key = VacancyData::fingerprint($data);
                if (isset($seen[$key])) { $counts['skipped']++; continue; }
                $seen[$key] = true;
                $existing = $masters['existing'][$key][0] ?? null;
                if ($existing&&!$updateExisting) { $counts['skipped']++; continue; }
                $data['import_key'] = $key;
                $data['updated_at'] = now();
                if ($existing) { DB::table('vacancies')->where('id',$existing)->update($data); $counts['updated']++; }
                else { $inserted=DB::table('vacancies')->insertOrIgnore($data+['created_at'=>now()]); $inserted?$counts['added']++:$counts['skipped']++; }
            }
            Activity::log('Import lowongan: '.$counts['added'].' baru, '.$counts['updated'].' diperbarui, '.$counts['skipped'].' dilewati','Rekrutmen');
            return $counts;
        },3);
    }

    public function values(array $data,mixed $number): array
    {
        return [$number,$data['title'],$data['department'],$data['position']??'',$data['slots'],$data['deadline']??'',$data['status'],$data['description']];
    }

    public function template(): Spreadsheet
    {
        $workbook = new Spreadsheet;
        $sheet = $workbook->getActiveSheet()->setTitle('Lowongan');
        $sheet->fromArray(self::HEADERS,null,'A1');
        $sheet->getStyle('A1:H1')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A1:H1')->getFill()->setFillType('solid')->getStartColor()->setARGB('FF7760CE');
        $sheet->getStyle('A1:H1')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(1)->setRowHeight(34);
        $sheet->freezePane('C2');
        foreach (['A'=>7,'B'=>30,'C'=>27,'D'=>27,'E'=>20,'F'=>21,'G'=>16,'H'=>60] as $column=>$width) $sheet->getColumnDimension($column)->setWidth($width);
        for ($line=2;$line<=501;$line++) $sheet->getCell('G'.$line)->getDataValidation()->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setShowErrorMessage(true)->setFormula1('"Dibuka,Ditutup"');
        $departments = $workbook->createSheet()->setTitle('Departemen');
        $departments->fromArray(['NAMA DEPARTEMEN','KODE'],null,'A1');
        $line=2;
        foreach (DB::table('departments')->orderBy('name')->get() as $department) {
            $departments->setCellValueExplicit('A'.$line,$department->name,DataType::TYPE_STRING);
            $departments->setCellValueExplicit('B'.$line,$department->code,DataType::TYPE_STRING);$line++;
        }
        $positions = $workbook->createSheet()->setTitle('Jabatan');
        $positions->fromArray(['DEPARTEMEN','JABATAN'],null,'A1');$line=2;
        foreach (DB::table('positions as p')->join('departments as d','d.id','=','p.department_id')->orderBy('d.name')->orderBy('p.name')->get(['d.name as department','p.name']) as $position) {
            $positions->setCellValueExplicit('A'.$line,$position->department,DataType::TYPE_STRING);
            $positions->setCellValueExplicit('B'.$line,$position->name,DataType::TYPE_STRING);$line++;
        }
        foreach ([$departments,$positions] as $reference) { $reference->getColumnDimension('A')->setWidth(35);$reference->getColumnDimension('B')->setWidth(35); }
        $notes = $workbook->createSheet()->setTitle('Petunjuk');
        $notes->fromArray([
            ['Isi sheet Lowongan; maksimal 2.000 baris dan 5 MB. Judul kolom boleh diurutkan ulang.'],
            ['NAMA LOWONGAN, DEPARTEMEN, JUMLAH KEBUTUHAN, BATAS LAMARAN, STATUS, DESKRIPSI & KUALIFIKASI wajib diisi.'],
            ['NO dan POSISI/JABATAN boleh tidak disertakan. Jabatan boleh kosong.'],
            ['Departemen dapat diisi dengan nama atau kode dari sheet Departemen. Jabatan harus berada di departemen yang dipilih.'],
            ['Departemen/jabatan baru hanya ditambahkan jika pilihan penambahan data baru dicentang pada pratinjau. Kode departemen baru dibuat otomatis; level jabatan baru adalah 1.'],
            ['Jumlah kebutuhan: bilangan bulat 1–1000. Status: Dibuka atau Ditutup.'],
            ['Tanggal: 31/12/2026, 2026-12-31, 31 Desember 2026, atau tanggal Excel.'],
            ['Lowongan dengan nama, departemen, jabatan, dan batas lamaran yang sama dilewati.'],
            ['Pilihan Perbarui lowongan yang sama mengganti jumlah kebutuhan, status, dan deskripsi tanpa mengganti ID atau data kandidat.'],
            ['NO hanya nomor urut. Rumus tidak diimpor; salin sebagai nilai.'],
        ],null,'A1');
        $notes->getColumnDimension('A')->setWidth(110);$notes->getStyle('A1:A10')->getAlignment()->setWrapText(true);
        $workbook->setActiveSheetIndex(0);
        return $workbook;
    }
}
