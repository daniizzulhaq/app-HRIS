<?php

namespace App\Services;

use App\Support\RecruitmentPlatforms;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Monthly recruitment report in the company's "LAPORAN RECRUITMENT" layout:
 * REPORT (per position and channel), KEHADIRAN (per call day) and PRODUKSI (per channel).
 *
 * The report is kept as one data array per month:
 *   report.channels[], report.rows[{position, channels{name:n}, present, absent, interview_yes, interview_no,
 *                                   follow_up_yes, follow_up_no, accepted, rejected}]
 *   attendance.days[], attendance.rows[{position, days{day:[present, absent]}}]
 *   production.rows[{channel, applicants, present, absent, accepted, rejected, resign{bucket:n}}]
 * It comes either from an imported spreadsheet or from candidate data, and is written back in the same layout.
 */
class RecruitmentReport
{
    // Channels always shown on REPORT, in the company's order; other channels follow.
    public const CHANNELS = ['PINTARNYA', 'DIRECT', 'EMAIL', 'GLINTS', 'JOBSTREET', 'KARIRHUB', 'WEBMAIL'];
    public const PRODUCTION = 'PRODUKSI';
    public const RESIGN_BUCKETS = ['< 1 DAY', '1 DAY', '< 1 WEEK', '1 WEEK', '< 2 WEEK', '2 WEEK', '>2 WEEK', '1 M', '> 1 M'];
    public const COUNTS = ['present', 'absent', 'interview_yes', 'interview_no', 'follow_up_yes', 'follow_up_no', 'accepted', 'rejected'];
    public const MAX_ROWS = 500;
    private const MONTHS = ['JANUARI' => 1, 'FEBRUARI' => 2, 'MARET' => 3, 'APRIL' => 4, 'MEI' => 5, 'JUNI' => 6, 'JULI' => 7, 'AGUSTUS' => 8, 'SEPTEMBER' => 9, 'OKTOBER' => 10, 'NOVEMBER' => 11, 'DESEMBER' => 12,
        'JANUARY' => 1, 'FEBRUARY' => 2, 'MARCH' => 3, 'MAY' => 5, 'JUNE' => 6, 'JULY' => 7, 'AUGUST' => 8, 'OCTOBER' => 10, 'DECEMBER' => 12];

    // ---------------------------------------------------------------- data sources

    public static function empty(): array
    {
        return ['report' => ['channels' => self::CHANNELS, 'rows' => []], 'attendance' => ['days' => [], 'rows' => []], 'production' => ['rows' => []]];
    }

    /** Imported report for the month if there is one, otherwise the report computed from candidate data. */
    public function forMonth(CarbonImmutable $month): array
    {
        $stored = DB::table('recruitment_reports')->where('period', $month->startOfMonth()->toDateString())->value('data');
        return $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : $this->fromCandidates($this->candidates($month));
    }

    public function candidates(CarbonImmutable $month)
    {
        $from = $month->startOfMonth()->toDateString();
        $to = $month->endOfMonth()->toDateString();
        return DB::table('applicants')->leftJoin('vacancies', 'vacancies.id', '=', 'applicants.vacancy_id')
            ->select('applicants.*', DB::raw("COALESCE(NULLIF(applicants.division, ''), vacancies.title) as division"))
            ->where(function ($query) use ($from, $to) {
                $query->whereBetween('applicants.call_date', [$from, $to])
                    ->orWhere(fn ($query) => $query->whereNull('applicants.call_date')->whereBetween(DB::raw('DATE(applicants.created_at)'), [$from, $to]));
            })->orderBy('applicants.id')->get();
    }

    public function fromCandidates(iterable $candidates): array
    {
        $rows = collect($candidates)->map(function ($row) {
            $row = (object)(array)$row;
            $row->position = mb_strtoupper(trim((string)($row->division ?? ''))) ?: 'TANPA BAGIAN';
            $row->channel = mb_strtoupper(RecruitmentPlatforms::normalize($row->source ?? null) ?? 'Lainnya');
            $row->day = (int)CarbonImmutable::parse($row->call_date ?? $row->created_at)->day;
            foreach (['attendance', 'follow_up_at', 'decision'] as $field) $row->$field ??= null;
            return $row;
        });
        $counts = fn ($group) => [
            'present' => $group->where('attendance', 'HADIR')->count(),
            'absent' => $group->where('attendance', 'TIDAK')->count(),
            'follow_up_yes' => $group->whereNotNull('follow_up_at')->count(),
            'follow_up_no' => $group->where('attendance', 'HADIR')->whereNull('follow_up_at')->where('decision', 'Ditolak')->count(),
            'accepted' => $group->where('decision', 'Diterima')->count(),
            'rejected' => $group->where('decision', 'Ditolak')->count(),
        ];
        $data = self::empty();
        $general = $rows->where('position', '!=', self::PRODUCTION);
        foreach ($general->pluck('channel')->unique()->sort() as $channel) if (!in_array($channel, $data['report']['channels'], true)) $data['report']['channels'][] = $channel;
        foreach ($general->groupBy('position')->sortKeys() as $position => $group) {
            $c = $counts($group);
            // Attending the call is the first interview, as in the company's draft.
            $c += ['interview_yes' => $c['present'], 'interview_no' => $c['absent']];
            $row = ['position' => $position, 'channels' => $group->countBy('channel')->all()];
            foreach (self::COUNTS as $key) $row[$key] = $c[$key];
            $data['report']['rows'][] = $row;
        }
        $data['attendance']['days'] = $rows->pluck('day')->unique()->sort()->values()->all();
        foreach ($rows->groupBy('position')->sortKeys() as $position => $group) {
            $days = [];
            foreach ($group->groupBy('day') as $day => $byDay) $days[$day] = [$byDay->where('attendance', 'HADIR')->count(), $byDay->where('attendance', 'TIDAK')->count()];
            $data['attendance']['rows'][] = ['position' => $position, 'days' => $days];
        }
        foreach ($rows->where('position', self::PRODUCTION)->groupBy('channel')->sortKeys() as $channel => $group) {
            $c = $counts($group);
            $data['production']['rows'][] = ['channel' => $channel, 'applicants' => $group->count(), 'resign' => [], 'present' => $c['present'], 'absent' => $c['absent'], 'accepted' => $c['accepted'], 'rejected' => $c['rejected']];
        }
        return $data;
    }

    public static function totals(array $data): array
    {
        $rows = collect($data['report']['rows'] ?? []);
        $production = collect($data['production']['rows'] ?? []);
        return [
            'positions' => $rows->count(),
            'applicants' => $rows->sum(fn ($row) => array_sum($row['channels'])) + $production->sum('applicants'),
            'present' => $rows->sum('present') + $production->sum('present'),
            'accepted' => $rows->sum('accepted') + $production->sum('accepted'),
        ];
    }

    // ---------------------------------------------------------------- import

    private function key(mixed $value): string
    {
        return preg_replace('/[^A-Z0-9<>]/', '', mb_strtoupper(trim((string)$value)));
    }

    public function read(UploadedFile $file, ?CarbonImmutable $month = null): array
    {
        try {
            $type = IOFactory::identify($file->getRealPath(), ['Xlsx', 'Xls']);
            $reader = IOFactory::createReader($type);
            foreach ($reader->listWorksheetInfo($file->getRealPath()) as $info) {
                if ($info['totalRows'] > self::MAX_ROWS + 40 || $info['totalColumns'] > 120) throw ValidationException::withMessages(['file' => 'Maksimal 500 baris dan 120 kolom per sheet.']);
            }
            $workbook = $reader->load($file->getRealPath());
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw ValidationException::withMessages(['file' => 'File tidak dapat dibaca. Gunakan Excel (.xlsx/.xls) sesuai template laporan recruitment.']);
        }
        try {
            $errors = [];
            $data = self::empty();
            $found = [];
            foreach ($workbook->getAllSheets() as $sheet) {
                $header = $this->locate($sheet);
                if (!$header || isset($found[$header['type']])) continue;
                $found[$header['type']] = $sheet->getTitle();
                $month ??= $this->period($sheet);
                match ($header['type']) {
                    'report' => $data['report'] = $this->readReport($sheet, $header, $errors),
                    'attendance' => $data['attendance'] = $this->readAttendance($sheet, $header, $errors),
                    'production' => $data['production'] = $this->readProduction($sheet, $header, $errors),
                };
            }
            if (!isset($found['report'])) throw ValidationException::withMessages(['file' => 'Sheet REPORT tidak ditemukan. Baris judul harus memuat kolom Posisi dan Media / Saluran Recruitment seperti template.']);
            if (!$month) throw ValidationException::withMessages(['file' => 'Periode tidak terbaca. Tulis "Periode November 2026" di atas tabel atau pilih bulan laporan.']);
            if (!$data['report']['rows'] && !$data['production']['rows']) throw ValidationException::withMessages(['file' => 'File belum berisi data posisi.']);
            return ['period' => $month->startOfMonth()->toDateString(), 'data' => $data, 'sheets' => $found, 'errors' => $errors];
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    /** True when a workbook uploaded to another import is actually this monthly report. */
    public static function looksLikeReport(Spreadsheet $workbook): bool
    {
        foreach ($workbook->getAllSheets() as $sheet) {
            for ($line = 1; $line <= min(15, $sheet->getHighestDataRow()); $line++) {
                for ($column = 1; $column <= 30; $column++) {
                    if (preg_replace('/[^A-Z]/', '', mb_strtoupper((string)$sheet->getCell([$column, $line])->getValue())) === 'MEDIASALURANRECRUITMENT') return true;
                }
            }
        }
        return false;
    }

    public const WRONG_IMPORT = 'File ini adalah laporan recruitment bulanan (REPORT/KEHADIRAN/PRODUKSI). Import melalui tab Laporan recruitment di menu Rekrutmen.';

    private function period(Worksheet $sheet): ?CarbonImmutable
    {
        for ($line = 1; $line <= 4; $line++) {
            for ($column = 1; $column <= 30; $column++) {
                $text = mb_strtoupper((string)$sheet->getCell([$column, $line])->getValue());
                if (preg_match('/PERIODE\s+([A-Z]+)\s+(\d{4})/u', $text, $match) && isset(self::MONTHS[$match[1]])) {
                    return CarbonImmutable::create((int)$match[2], self::MONTHS[$match[1]], 1);
                }
            }
        }
        return null;
    }

    /** Finds the header row and which of the three report sheets this is. */
    private function locate(Worksheet $sheet): ?array
    {
        $lastColumn = min(120, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
        for ($line = 1; $line <= min(15, $sheet->getHighestDataRow()); $line++) {
            $columns = [];
            for ($column = 1; $column <= $lastColumn; $column++) {
                $key = $this->key($sheet->getCell([$column, $line])->getValue());
                if ($key !== '' && !isset($columns[$key])) $columns[$key] = $column;
            }
            $media = $columns['MEDIASALURANRECRUITMENT'] ?? null;
            $position = $columns['POSISI'] ?? null;
            if ($media && $position) return ['type' => $position < $media ? 'report' : 'production', 'line' => $line, 'columns' => $columns, 'last' => $lastColumn];
            if ($position && isset($columns['TOTAL'], $columns['HADIR'])) return ['type' => 'attendance', 'line' => $line, 'columns' => $columns, 'last' => $lastColumn];
        }
        return null;
    }

    private function number(Worksheet $sheet, int $column, int $line, array &$errors): int
    {
        if ($column < 1) return 0;
        $cell = $sheet->getCell([$column, $line]);
        try { $value = $cell->getCalculatedValue(); } catch (\Throwable) { $value = '#ERR'; }
        if ($value === null || $value === '' || $value === '-') return 0;
        if (is_numeric($value) && (float)$value >= 0 && floor((float)$value) == (float)$value) return (int)$value;
        $errors[] = $sheet->getTitle().' '.$cell->getCoordinate().': isi dengan angka bulat 0 atau lebih.';
        return 0;
    }

    private function label(Worksheet $sheet, int $column, int $line): string
    {
        try { $value = $sheet->getCell([$column, $line])->getCalculatedValue(); } catch (\Throwable) { $value = ''; }
        return preg_replace('/\s+/u', ' ', mb_strtoupper(trim((string)$value)));
    }

    private function dataLines(Worksheet $sheet, int $from, int $labelColumn, int $noColumn): \Generator
    {
        $count = 0;
        for ($line = $from; $line <= $sheet->getHighestDataRow(); $line++) {
            if ($this->key($this->label($sheet, $noColumn, $line)) === 'TOTAL' || $this->key($this->label($sheet, $labelColumn, $line)) === 'TOTAL') break;
            $label = $this->label($sheet, $labelColumn, $line);
            if ($label === '') continue;
            if (++$count > self::MAX_ROWS) throw ValidationException::withMessages(['file' => 'Maksimal 500 baris data per sheet.']);
            yield $line => $label;
        }
    }

    private function readReport(Worksheet $sheet, array $header, array &$errors): array
    {
        $c = $header['columns'];
        $line = $header['line'];
        $total = $c['TOTALPELAMARPELAMAR'] ?? $c['TOTALPELAMAR'] ?? null;
        if (!$total) throw ValidationException::withMessages(['file' => 'Sheet '.$sheet->getTitle().': kolom Total Pelamar tidak ditemukan.']);
        $channels = [];
        for ($column = $c['MEDIASALURANRECRUITMENT']; $column < $total; $column++) {
            $name = $this->label($sheet, $column, $line + 1);
            if ($name !== '') $channels[$column] = $name;
        }
        if (!$channels) throw ValidationException::withMessages(['file' => 'Sheet '.$sheet->getTitle().': nama media / saluran recruitment pada baris di bawah judul belum diisi.']);
        if (count(array_unique($channels)) !== count($channels)) throw ValidationException::withMessages(['file' => 'Sheet '.$sheet->getTitle().': ada nama media / saluran recruitment yang berulang.']);
        $pairs = ['KEHADIRAN' => ['present', 'absent'], 'INTERVIEW' => ['interview_yes', 'interview_no'], 'INTERVIEWLANJUTAN' => ['follow_up_yes', 'follow_up_no'], 'DITERIMA' => ['accepted', 'rejected']];
        foreach ($pairs as $heading => $_) if (!isset($c[$heading])) throw ValidationException::withMessages(['file' => 'Sheet '.$sheet->getTitle().': kolom '.ucwords(strtolower(str_replace('LANJUTAN', ' LANJUTAN', $heading))).' tidak ditemukan.']);
        $rows = [];
        foreach ($this->dataLines($sheet, $line + 2, $c['POSISI'], $c['NO'] ?? 1) as $at => $position) {
            $row = ['position' => $position, 'channels' => []];
            foreach ($channels as $column => $name) {
                $value = $this->number($sheet, $column, $at, $errors);
                if ($value) $row['channels'][$name] = $value;
            }
            foreach ($pairs as $heading => [$yes, $no]) {
                $row[$yes] = $this->number($sheet, $c[$heading], $at, $errors);
                $row[$no] = $this->number($sheet, $c[$heading] + 1, $at, $errors);
            }
            $rows[] = $row;
        }
        return ['channels' => array_values($channels), 'rows' => $rows];
    }

    private function readAttendance(Worksheet $sheet, array $header, array &$errors): array
    {
        $line = $header['line'];
        $days = [];
        for ($column = $header['columns']['POSISI'] + 1; $column < $header['columns']['TOTAL']; $column++) {
            $value = $sheet->getCell([$column, $line])->getValue();
            if (is_numeric($value) && $value >= 1 && $value <= 31) $days[$column] = (int)$value;
        }
        $rows = [];
        foreach ($this->dataLines($sheet, $line + 2, $header['columns']['POSISI'], $header['columns']['POSISI']) as $at => $position) {
            $row = ['position' => $position, 'days' => []];
            foreach ($days as $column => $day) {
                $pair = [$this->number($sheet, $column, $at, $errors), $this->number($sheet, $column + 1, $at, $errors)];
                if ($pair[0] || $pair[1]) $row['days'][$day] = $pair;
            }
            $rows[] = $row;
        }
        return ['days' => array_values($days), 'rows' => $rows];
    }

    private function readProduction(Worksheet $sheet, array $header, array &$errors): array
    {
        $c = $header['columns'];
        $line = $header['line'];
        $total = $c['TOTALPELAMARPELAMAR'] ?? $c['TOTALPELAMAR'] ?? null;
        $buckets = [];
        $wanted = array_combine(array_map($this->key(...), self::RESIGN_BUCKETS), self::RESIGN_BUCKETS);
        for ($column = 1; $column <= $header['last']; $column++) {
            $key = $this->key($sheet->getCell([$column, $line + 1])->getValue());
            if (isset($wanted[$key])) $buckets[$column] = $wanted[$key];
        }
        $rows = [];
        foreach ($this->dataLines($sheet, $line + 2, $c['MEDIASALURANRECRUITMENT'], $c['NO'] ?? 1) as $at => $channel) {
            $applicants = $total ? $this->number($sheet, $total, $at, $errors) : 0;
            $row = ['channel' => $channel, 'applicants' => $applicants ?: $this->number($sheet, $c['POSISI'], $at, $errors), 'resign' => []];
            foreach (['KEHADIRAN' => ['present', 'absent'], 'DITERIMA' => ['accepted', 'rejected']] as $heading => [$yes, $no]) {
                $row[$yes] = isset($c[$heading]) ? $this->number($sheet, $c[$heading], $at, $errors) : 0;
                $row[$no] = isset($c[$heading]) ? $this->number($sheet, $c[$heading] + 1, $at, $errors) : 0;
            }
            foreach ($buckets as $column => $bucket) {
                $value = $this->number($sheet, $column, $at, $errors);
                if ($value) $row['resign'][$bucket] = $value;
            }
            $rows[] = $row;
        }
        return ['rows' => $rows];
    }

    public function save(array $preview, bool $replace): string
    {
        if ($preview['errors']) throw ValidationException::withMessages(['file' => 'Perbaiki sel yang bermasalah lalu unggah ulang. Laporan belum disimpan.']);
        return DB::transaction(function () use ($preview, $replace) {
            $exists = DB::table('recruitment_reports')->where('period', $preview['period'])->lockForUpdate()->exists();
            if ($exists && !$replace) throw ValidationException::withMessages(['replace' => 'Laporan bulan ini sudah ada. Centang ganti laporan untuk menimpanya.']);
            $values = ['data' => json_encode($preview['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'file_name' => $preview['file_name'] ?? null, 'imported_by' => auth()->id(), 'updated_at' => now()];
            $exists ? DB::table('recruitment_reports')->where('period', $preview['period'])->update($values)
                : DB::table('recruitment_reports')->insert($values + ['period' => $preview['period'], 'created_at' => now()]);
            $label = CarbonImmutable::parse($preview['period'])->locale('id')->translatedFormat('F Y');
            Activity::log(($exists ? 'Mengganti' : 'Import').' laporan recruitment '.$label, 'Rekrutmen');
            return $exists ? 'updated' : 'added';
        });
    }

    // ---------------------------------------------------------------- export

    public function workbook(CarbonImmutable $month, ?array $data = null, bool $template = false): Spreadsheet
    {
        $data ??= $this->forMonth($month);
        if ($template) $data['attendance']['days'] = range(1, $month->daysInMonth);
        $period = 'Periode '.$month->locale('id')->translatedFormat('F Y');
        $company = DB::table('company_settings')->value('name') ?? '';
        return $this->build($period, $data, $company, $template);
    }

    public function build(string $period, array $data, string $company, bool $template = false): Spreadsheet
    {
        $workbook = new Spreadsheet;
        $this->report($workbook->getActiveSheet()->setTitle('REPORT'), $data['report'], $period, $company, $template);
        $this->attendance($workbook->createSheet()->setTitle('KEHADIRAN'), $data['attendance'], $period, $company, $template);
        $this->production($workbook->createSheet()->setTitle('PRODUKSI'), $data['production'], $period, $template);
        $workbook->setActiveSheetIndex(0);
        return $workbook;
    }

    private function col(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index);
    }

    private function frame(Worksheet $sheet, string $range, bool $header = false): void
    {
        $style = $sheet->getStyle($range);
        $style->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        if ($header) {
            $style->getFont()->setBold(true);
            $style->getFill()->setFillType('solid')->getStartColor()->setARGB('FFD9E1F2');
            $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        }
    }

    private function value(Worksheet $sheet, string $cell, int $value): void
    {
        if ($value) $sheet->setCellValue($cell, $value);
    }

    private function report(Worksheet $sheet, array $report, string $period, string $company, bool $template): void
    {
        $channels = $report['channels'] ?: self::CHANNELS;
        foreach ($report['rows'] as $row) foreach (array_keys($row['channels']) as $name) if (!in_array($name, $channels, true)) $channels[] = $name;
        $first = 3;
        $lastChannel = $first + count($channels) - 1;
        $c = fn (int $offset) => $this->col($lastChannel + $offset);
        // After the channels: total, H, TH, interview Y/T, lanjutan Y/T, diterima Y/T, then six percentages.
        $last = $c(15);

        $sheet->setCellValue('B1', $period)->mergeCells('B1:C1');
        $sheet->setCellValue($c(12).'1', $company)->mergeCells($c(12).'1:'.$last.'1');
        $sheet->setCellValue('A2', 'Report Recruitment')->mergeCells('A2:'.$last.'2');
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->setCellValue('A3', 'No')->mergeCells('A3:A4');
        $sheet->setCellValue('B3', 'Posisi')->mergeCells('B3:B4');
        $sheet->setCellValue('C3', 'Media / Saluran Recruitment')->mergeCells('C3:'.$this->col($lastChannel).'3');
        foreach ($channels as $index => $channel) $sheet->setCellValue($this->col($first + $index).'4', $channel);
        $sheet->setCellValue($c(1).'3', 'Total Pelamar (Pelamar)')->mergeCells($c(1).'3:'.$c(1).'4');
        foreach ([2 => ['Kehadiran', 'H', 'TH'], 4 => ['Interview', 'Y', 'T'], 6 => ['Interview Lanjutan', 'Y', 'T'], 8 => ['Diterima', 'Y', 'T']] as $offset => [$title, $yes, $no]) {
            $sheet->setCellValue($c($offset).'3', $title)->mergeCells($c($offset).'3:'.$c($offset + 1).'3');
            $sheet->setCellValue($c($offset).'4', $yes);
            $sheet->setCellValue($c($offset + 1).'4', $no);
        }
        foreach (['% Kehadiran', '% Tidak Hadir', '% Lolos ke Interview', '% Lolos ke Interview Lanjutan', '% Diterima', '% Conversion Rate Total'] as $index => $title) {
            $sheet->setCellValue($c(10 + $index).'3', $title)->mergeCells($c(10 + $index).'3:'.$c(10 + $index).'4');
        }
        $this->frame($sheet, 'A3:'.$last.'4', true);
        $sheet->getRowDimension(3)->setRowHeight(32);

        $rows = $report['rows'];
        if ($template && !$rows) $rows = array_fill(0, 15, null);
        $line = 5;
        foreach ($rows as $row) {
            $sheet->setCellValue('A'.$line, $line - 4);
            if ($row) {
                $sheet->setCellValue('B'.$line, $row['position']);
                foreach ($channels as $index => $channel) $this->value($sheet, $this->col($first + $index).$line, $row['channels'][$channel] ?? 0);
                foreach (self::COUNTS as $index => $key) $this->value($sheet, $c(2 + $index).$line, $row[$key] ?? 0);
            }
            $sheet->setCellValue($c(1).$line, '=SUM(C'.$line.':'.$this->col($lastChannel).$line.')');
            $this->percentages($sheet, $c, $line);
            $line++;
        }
        $total = $line;
        $sheet->setCellValue('A'.$total, 'Total')->mergeCells('A'.$total.':B'.$total);
        for ($column = $first; $column <= $lastChannel + 9; $column++) {
            $letter = $this->col($column);
            $sheet->setCellValue($letter.$total, $total > 5 ? '=SUM('.$letter.'5:'.$letter.($total - 1).')' : 0);
        }
        $this->percentages($sheet, $c, $total);
        $sheet->getStyle('A'.$total.':'.$last.$total)->getFont()->setBold(true);
        $this->frame($sheet, 'A5:'.$last.$total);
        $sheet->getStyle($c(10).'5:'.$last.$total)->getNumberFormat()->setFormatCode('0%');
        $sheet->getStyle('C5:'.$last.$total)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->getColumnDimension('B')->setWidth(30);
        for ($column = $first; $column <= $lastChannel + 9; $column++) $sheet->getColumnDimension($this->col($column))->setWidth(11);
        for ($offset = 10; $offset <= 15; $offset++) $sheet->getColumnDimension($c($offset))->setWidth(14);
        $sheet->freezePane('C5');
    }

    private function percentages(Worksheet $sheet, callable $c, int $line): void
    {
        foreach ([10 => 2, 11 => 3, 12 => 4, 13 => 6, 14 => 8, 15 => 8] as $offset => $source) {
            $sheet->setCellValue($c($offset).$line, '=IFERROR('.$c($source).$line.'/'.$c(1).$line.',0)');
        }
    }

    private function attendance(Worksheet $sheet, array $attendance, string $period, string $company, bool $template): void
    {
        $days = $attendance['days'];
        $lastDay = 1 + count($days) * 2;
        $total = $this->col($lastDay + 1);
        $present = $this->col($lastDay + 2);
        $absent = $this->col($lastDay + 3);
        $sheet->setCellValue('A2', $period);
        $sheet->setCellValue($this->col(max(2, $lastDay - 1)).'2', $company);
        $sheet->getStyle('A2')->getFont()->setBold(true);
        $sheet->setCellValue('A4', 'POSISI')->mergeCells('A4:A5');
        foreach ($days as $index => $day) {
            $h = $this->col(2 + $index * 2);
            $t = $this->col(3 + $index * 2);
            $sheet->setCellValue($h.'4', $day)->mergeCells($h.'4:'.$t.'4');
            $sheet->setCellValue($h.'5', 'H');
            $sheet->setCellValue($t.'5', 'T');
        }
        $sheet->setCellValue($total.'4', 'TOTAL')->mergeCells($total.'4:'.$total.'5');
        $sheet->setCellValue($present.'4', 'Hadir')->mergeCells($present.'4:'.$present.'5');
        $sheet->setCellValue($absent.'4', 'Tidak')->mergeCells($absent.'4:'.$absent.'5');
        $this->frame($sheet, 'A4:'.$absent.'5', true);

        $rows = $attendance['rows'];
        if ($template && !$rows) $rows = array_fill(0, 15, null);
        $line = 6;
        foreach ($rows as $row) {
            $hadir = [];
            $tidak = [];
            if ($row) $sheet->setCellValue('A'.$line, $row['position']);
            foreach ($days as $index => $day) {
                $h = $this->col(2 + $index * 2);
                $t = $this->col(3 + $index * 2);
                if ($row) {
                    $this->value($sheet, $h.$line, $row['days'][$day][0] ?? 0);
                    $this->value($sheet, $t.$line, $row['days'][$day][1] ?? 0);
                }
                $hadir[] = $h.$line;
                $tidak[] = $t.$line;
            }
            $sheet->setCellValue($total.$line, $days ? '=SUM(B'.$line.':'.$this->col($lastDay).$line.')' : 0);
            $sheet->setCellValue($present.$line, $hadir ? '='.implode('+', $hadir) : 0);
            $sheet->setCellValue($absent.$line, $tidak ? '='.implode('+', $tidak) : 0);
            $line++;
        }
        $sheet->setCellValue('A'.$line, 'TOTAL');
        for ($column = 2; $column <= $lastDay + 3; $column++) {
            $letter = $this->col($column);
            $sheet->setCellValue($letter.$line, $line > 6 ? '=SUM('.$letter.'6:'.$letter.($line - 1).')' : 0);
        }
        $sheet->getStyle('A'.$line.':'.$absent.$line)->getFont()->setBold(true);
        $this->frame($sheet, 'A6:'.$absent.$line);
        $sheet->getStyle('B6:'.$absent.$line)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->setCellValue('A'.($line + 2), 'H = Hadir');
        $sheet->setCellValue('A'.($line + 3), 'T = Tidak Hadir');
        $sheet->getColumnDimension('A')->setWidth(30);
        for ($column = 2; $column <= $lastDay; $column++) $sheet->getColumnDimension($this->col($column))->setWidth(5);
        $sheet->freezePane('B6');
    }

    private function production(Worksheet $sheet, array $production, string $period, bool $template): void
    {
        $sheet->setCellValue('B2', $period)->mergeCells('B2:C2');
        $sheet->setCellValue('A3', 'Report Recruitment Produksi')->mergeCells('A3:U3');
        $sheet->getStyle('A3')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        foreach (['A' => 'No', 'B' => 'Media / Saluran Recruitment', 'D' => 'Total Pelamar (Pelamar)', 'I' => '% Kehadiran', 'J' => '% Tidak Hadir', 'K' => '% Diterima', 'U' => 'TOTAL'] as $column => $title) {
            $sheet->setCellValue($column.'4', $title)->mergeCells($column.'4:'.$column.'5');
        }
        $sheet->setCellValue('C4', 'POSISI')->setCellValue('C5', 'Produksi');
        $sheet->setCellValue('E4', 'Kehadiran')->mergeCells('E4:F4')->setCellValue('E5', 'H')->setCellValue('F5', 'TH');
        $sheet->setCellValue('G4', 'Diterima')->mergeCells('G4:H4')->setCellValue('G5', 'Y')->setCellValue('H5', 'T');
        $sheet->setCellValue('L4', 'RESIGN')->mergeCells('L4:T4');
        foreach (self::RESIGN_BUCKETS as $index => $bucket) $sheet->setCellValue($this->col(12 + $index).'5', $bucket);
        $this->frame($sheet, 'A4:U5', true);

        $rows = $production['rows'];
        if ($template && !$rows) $rows = array_fill(0, 8, null);
        $line = 6;
        foreach ($rows as $row) {
            $sheet->setCellValue('A'.$line, $line - 5);
            if ($row) {
                $sheet->setCellValue('B'.$line, $row['channel']);
                $this->value($sheet, 'C'.$line, $row['applicants']);
                foreach (['E' => 'present', 'F' => 'absent', 'G' => 'accepted', 'H' => 'rejected'] as $column => $key) $this->value($sheet, $column.$line, $row[$key] ?? 0);
                foreach (self::RESIGN_BUCKETS as $index => $bucket) $this->value($sheet, $this->col(12 + $index).$line, $row['resign'][$bucket] ?? 0);
            }
            $sheet->setCellValue('D'.$line, '=C'.$line);
            foreach (['I' => 'E', 'J' => 'F', 'K' => 'G'] as $target => $source) $sheet->setCellValue($target.$line, '=IFERROR('.$source.$line.'/D'.$line.',0)');
            $sheet->setCellValue('U'.$line, '=SUM(L'.$line.':T'.$line.')');
            $line++;
        }
        $sheet->setCellValue('A'.$line, 'Total')->mergeCells('A'.$line.':B'.$line);
        foreach (['C', 'D', 'E', 'F', 'G', 'H', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'U'] as $column) {
            $sheet->setCellValue($column.$line, $line > 6 ? '=SUM('.$column.'6:'.$column.($line - 1).')' : 0);
        }
        foreach (['I' => 'E', 'J' => 'F', 'K' => 'G'] as $target => $source) $sheet->setCellValue($target.$line, '=IFERROR('.$source.$line.'/D'.$line.',0)');
        $sheet->getStyle('A'.$line.':U'.$line)->getFont()->setBold(true);
        $this->frame($sheet, 'A6:U'.$line);
        $sheet->getStyle('I6:K'.$line)->getNumberFormat()->setFormatCode('0%');
        $sheet->getStyle('C6:U'.$line)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->getColumnDimension('B')->setWidth(30);
        foreach (range('C', 'U') as $column) $sheet->getColumnDimension($column)->setWidth(10);
    }
}
