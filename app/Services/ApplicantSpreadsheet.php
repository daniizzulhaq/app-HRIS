<?php

namespace App\Services;

use App\Support\ApplicantData;
use App\Support\RecruitmentPlatforms;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Support\SpreadsheetDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class ApplicantSpreadsheet
{
    public const HEADERS = ['NO', 'TANGGAL PANGGILAN', 'NAMA', 'BAGIAN', 'NO AKUN', 'PLATFORM', 'NOMOR TLP', 'HADIR/TIDAK', 'INTERVIEW LANJUTAN', 'DITERIMA/TIDAK', 'TANGGAL MASUK'];
    public const FIELDS = ['sequence', 'call_date', 'name', 'division', 'account_number', 'source', 'phone', 'attendance', 'follow_up_at', 'decision', 'start_date'];
    public const MAX_ROWS = 2000;

    private function header(string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($value));
    }

    public function read(UploadedFile $file): array
    {
        try {
            $type = IOFactory::identify($file->getRealPath(), ['Xlsx', 'Xls', 'Csv']);
            $reader = IOFactory::createReader($type);
            $info = $reader->listWorksheetInfo($file->getRealPath());
            foreach ($info as $sheetInfo) {
                if ($sheetInfo['totalRows'] > self::MAX_ROWS + 20 || $sheetInfo['totalColumns'] > 64) {
                    throw ValidationException::withMessages(['file' => 'Maksimal 2.000 baris data dan 64 kolom per sheet.']);
                }
            }
            $reader->setReadDataOnly(false)->setReadEmptyCells(false);
            $workbook = $reader->load($file->getRealPath());
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw ValidationException::withMessages(['file' => 'File tidak dapat dibaca. Gunakan Excel (.xlsx/.xls) atau CSV dengan kolom sesuai template.']);
        }

        try {
            $sheet = null;
            $columns = [];
            $headerRow = null;
            $expected = array_map($this->header(...), self::HEADERS);
            foreach ($workbook->getAllSheets() as $candidate) {
                for ($line = 1; $line <= min(20, $candidate->getHighestDataRow()); $line++) {
                    $found = [];
                    $repeated = false;
                    for ($column = 1; $column <= 64; $column++) {
                        $cell = $candidate->getCell([$column, $line]);
                        if ($cell->getDataType() === DataType::TYPE_FORMULA) continue;
                        $heading = $this->header((string)$cell->getValue());
                        if (in_array($heading, $expected, true)) {
                            if (isset($found[$heading])) $repeated = true;
                            $found[$heading] = $column;
                        }
                    }
                    if (count($found) === count($expected)) {
                        if ($repeated) throw ValidationException::withMessages(['file' => 'Ada judul kolom yang berulang. Setiap kolom template harus muncul satu kali.']);
                        $sheet = $candidate;
                        $headerRow = $line;
                        foreach ($expected as $index => $heading) $columns[self::FIELDS[$index]] = $found[$heading];
                        break 2;
                    }
                }
            }
            if (!$sheet && \App\Services\RecruitmentReport::looksLikeReport($workbook)) throw ValidationException::withMessages(['file' => \App\Services\RecruitmentReport::WRONG_IMPORT]);
            if (!$sheet) throw ValidationException::withMessages(['file' => 'Judul kolom belum sesuai. Gunakan 11 kolom pada template kandidat; urutan kolom boleh berbeda.']);
            $rows = [];
            $rules = [];
            foreach (config('modules.applicants.fields') as $field => $definition) {
                if (in_array($field, self::FIELDS, true)) $rules[$field] = $definition['rules'];
            }
            for ($line = $headerRow + 1; $line <= $sheet->getHighestDataRow(); $line++) {
                $values = [];
                $errors = [];
                foreach ($columns as $field => $column) {
                    $cell = $sheet->getCell([$column, $line]);
                    if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                        $errors[] = 'Kolom '.self::HEADERS[array_search($field, self::FIELDS)].' berisi rumus. Salin sebagai nilai terlebih dahulu.';
                        $values[$field] = null;
                    } elseif (in_array($field, ['call_date', 'follow_up_at', 'start_date'])) {
                        $values[$field] = $cell->getValue();
                    } else {
                        $values[$field] = trim($cell->getFormattedValue());
                        if ($values[$field] === '') $values[$field] = null;
                    }
                }
                if (!$errors && !array_filter(array_diff_key($values, ['sequence' => true]), fn ($value) => $value !== null && $value !== '')) continue;
                if (count($rows) >= self::MAX_ROWS) throw ValidationException::withMessages(['file' => 'Maksimal 2.000 kandidat per import.']);
                $data = array_diff_key($values, ['sequence' => true]);
                foreach (['call_date', 'follow_up_at', 'start_date'] as $field) {
                    try { $data[$field] = SpreadsheetDate::parse($data[$field]); }
                    catch (\InvalidArgumentException $exception) {
                        $errors[] = self::HEADERS[array_search($field, self::FIELDS)].': '.$exception->getMessage();
                        $data[$field] = null;
                    }
                }
                $attendance = strtoupper(trim((string)$data['attendance']));
                $data['attendance'] = match ($attendance) {
                    '', '-' => null, 'HADIR' => 'HADIR', 'TIDAK', 'TIDAK HADIR' => 'TIDAK', default => $attendance,
                };
                $decision = strtoupper(trim((string)$data['decision']));
                $data['decision'] = match ($decision) {
                    '', '-', 'MENUNGGU' => null, 'DITERIMA' => 'Diterima', 'DITOLAK', 'TIDAK', 'TIDAK DITERIMA' => 'Ditolak', default => $decision,
                };
                $data['stage'] = $data['decision'] ?: (!empty($data['call_date']) || !empty($data['follow_up_at']) ? 'Interview' : 'Lamaran');
                $data = ApplicantData::prepare($data);
                $validator = Validator::make($data, $rules, [], array_combine(self::FIELDS, self::HEADERS));
                $errors = [...$errors, ...$validator->errors()->all()];
                $rows[] = ['line' => $line, 'sequence' => $values['sequence'], 'data' => $data, 'errors' => $errors];
            }
            if (!$rows) throw ValidationException::withMessages(['file' => 'File belum berisi data kandidat.']);
            return $this->annotate($rows);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private function existing(bool $lock = false): array
    {
        $query = DB::table('applicants as a')->leftJoin('vacancies as v', 'v.id', '=', 'a.vacancy_id')->select('a.*', 'v.title as vacancy_title')->orderBy('a.id');
        if ($lock) $query->lockForUpdate();
        $existing = [];
        foreach ($query->get() as $candidate) {
            $data = (array)$candidate;
            $data['division'] = $data['division'] ?: $data['vacancy_title'];
            $data = ApplicantData::prepare($data);
            $existing[ApplicantData::fingerprint($data)] = $data;
        }
        return $existing;
    }

    public function annotate(array $rows): array
    {
        $existing = $this->existing();
        $seen = [];
        foreach ($rows as &$row) {
            $key = ApplicantData::fingerprint($row['data']);
            $row['existing_id'] = $existing[$key]['id'] ?? null;
            $row['duplicate_line'] = $seen[$key] ?? null;
            if (!$row['errors']) $seen[$key] ??= $row['line'];
        }
        unset($row);
        return $rows;
    }

    public function save(array $rows, bool $updateExisting = false): array
    {
        if (array_filter($rows, fn ($row) => count($row['errors']) > 0)) {
            throw ValidationException::withMessages(['file' => 'Perbaiki semua baris bermasalah lalu unggah ulang. Belum ada kandidat yang disimpan.']);
        }
        return DB::transaction(function () use ($rows, $updateExisting) {
            $existing = $this->existing(true);
            $counts = ['added' => 0, 'updated' => 0, 'skipped' => 0];
            $seen = [];
            foreach ($rows as $row) {
                $data = $row['data'];
                $key = ApplicantData::fingerprint($data);
                if (isset($seen[$key])) { $counts['skipped']++; continue; }
                $seen[$key] = true;
                $match = $existing[$key] ?? null;
                if ($match && !$updateExisting) { $counts['skipped']++; continue; }
                $data['import_key'] = $key;
                $data['updated_at'] = now();
                if ($match) {
                    if (empty($data['decision']) && !in_array($match['stage'], ['Diterima', 'Ditolak'], true)) $data['stage'] = $match['stage'];
                    // Only spreadsheet columns are updated; email, CV and lowongan are retained.
                    DB::table('applicants')->where('id', $match['id'])->update($data);
                    $counts['updated']++;
                } else {
                    DB::table('applicants')->insert($data + ['created_at' => now()]);
                    $counts['added']++;
                }
            }
            Activity::log('Import kandidat: '.$counts['added'].' baru, '.$counts['updated'].' diperbarui, '.$counts['skipped'].' dilewati', 'Rekrutmen');
            return $counts;
        });
    }

    public function values(array $candidate, int $number): array
    {
        $candidate = ApplicantData::prepare($candidate);
        $format = fn ($value, $format) => $value ? Carbon::parse($value)->locale('id')->translatedFormat($format) : '';
        return [$number, $format($candidate['call_date'] ?? null, 'j F Y'), $candidate['name'], $candidate['division'] ?? '', $candidate['account_number'] ?? '', strtoupper($candidate['source'] ?? ''), $candidate['phone'], $candidate['attendance'] ?? '', $format($candidate['follow_up_at'] ?? null, 'd/m/Y'), strtoupper($candidate['decision'] ?? ''), $format($candidate['start_date'] ?? null, 'd/m/Y')];
    }

    public function workbook(iterable $candidates = [], bool $template = false): Spreadsheet
    {
        $workbook = new Spreadsheet;
        $sheet = $workbook->getActiveSheet()->setTitle('Kandidat');
        $sheet->fromArray(self::HEADERS, null, 'A1');
        $sheet->getStyle('A1:K1')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A1:K1')->getFill()->setFillType('solid')->getStartColor()->setARGB('FF7760CE');
        $sheet->getStyle('A1:K1')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(1)->setRowHeight(34);
        $sheet->freezePane('D2');
        foreach (['A' => 7, 'B' => 23, 'C' => 28, 'D' => 23, 'E' => 14, 'F' => 19, 'G' => 21, 'H' => 17, 'I' => 22, 'J' => 20, 'K' => 20] as $column => $width) $sheet->getColumnDimension($column)->setWidth($width);
        $row = 2;
        foreach ($candidates as $candidate) {
            foreach ($this->values((array)$candidate, $row - 1) as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $row], $value, $column === 0 ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
            $row++;
        }
        $last = $template ? 501 : max(2, $row - 1);
        foreach (['E', 'G'] as $column) $sheet->getStyle($column.'2:'.$column.$last)->getNumberFormat()->setFormatCode('@');
        $sheet->setAutoFilter('A1:K'.max(1, $row - 1));
        if ($template) {
            $lists = ['F' => implode(',', array_map('strtoupper', array_keys(RecruitmentPlatforms::ACCOUNTS))), 'H' => 'HADIR,TIDAK', 'J' => 'DITERIMA,DITOLAK'];
            foreach ($lists as $column => $list) {
                for ($line = 2; $line <= 501; $line++) {
                    $sheet->getCell($column.$line)->getDataValidation()->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setShowErrorMessage(true)->setFormula1('"'.$list.'"');
                }
            }
            $reference = $workbook->createSheet()->setTitle('Platform');
            $reference->fromArray(['NO AKUN', 'PLATFORM'], null, 'A1');
            $index = 2;
            foreach (RecruitmentPlatforms::ACCOUNTS as $platform => $account) {
                $reference->setCellValueExplicit('A'.$index, $account, DataType::TYPE_STRING);
                $reference->setCellValue('B'.$index, strtoupper($platform));
                $index++;
            }
            $reference->getColumnDimension('A')->setWidth(16);
            $reference->getColumnDimension('B')->setWidth(24);
            $instructions = $workbook->createSheet()->setTitle('Petunjuk');
            $instructions->fromArray([
                ['Import kandidat'],
                ['Isi sheet Kandidat; maksimal 2.000 kandidat per file.'],
                ['BAGIAN dicatat sesuai spreadsheet. Tidak perlu membuat lowongan atau mengisi email.'],
                ['Tanggal: 1 Oktober 2026, 01/10/2026, 2026-10-01, atau tanggal Excel. Format angka tanggal adalah hari/bulan/tahun.'],
                ['NO hanya nomor urut dan tidak dipakai sebagai ID kandidat; nomor urut boleh berulang.'],
                ['NO AKUN dan NOMOR TLP memakai format Teks untuk menjaga nol di depan.'],
                ['Jika NO AKUN kosong, kode platform pada sheet Platform dipakai sebagai saran. Nomor akun yang diisi tetap dipertahankan.'],
                ['HADIR/TIDAK: HADIR atau TIDAK. DITERIMA/TIDAK: DITERIMA atau DITOLAK; boleh kosong.'],
                ['Kolom hasil seleksi dan tanggal yang belum diketahui boleh dikosongkan. NAMA, BAGIAN, NOMOR TLP wajib diisi.'],
                ['Kandidat yang cocok pada tanggal panggilan, nama, bagian, telepon, platform dan nomor akun dilewati.'],
                ['Aktifkan Perbarui kandidat yang sama pada pratinjau jika ingin mengganti data spreadsheet kandidat tersebut.'],
                ['Rumus tidak diimpor; salin dan tempel sebagai nilai.'],
            ], null, 'A1');
            $instructions->getColumnDimension('A')->setWidth(110);
            $instructions->getStyle('A1:A12')->getAlignment()->setWrapText(true);
            $workbook->setActiveSheetIndex(0);
        }
        return $workbook;
    }
}
