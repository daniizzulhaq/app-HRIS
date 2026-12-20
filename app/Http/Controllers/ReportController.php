<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Services\Activity;
use App\Services\ApplicantSpreadsheet;
use App\Services\GovernmentReportingSchedule;
use App\Support\Access;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportController extends Controller
{
    private function types(): array
    {
        $all = ['employees' => ['Data karyawan', 'employees'], 'attendance' => ['Kehadiran', 'attendance'], 'payroll' => ['Payroll & pembayaran', 'compensation'], 'workforce' => ['Pendataan ketenagakerjaan / WLKP', 'compliance'], 'government' => ['BPJS & PPh 21', 'compliance'], 'compliance' => ['Riwayat pelaporan pemerintah', 'compliance'], 'legal' => ['Pengelolaan legalitas', 'legal'], 'contracts' => ['Kontrak kerja', 'contracts'], 'performance' => ['Kinerja & KPI', 'performance'], 'recruitment' => ['Rekrutmen', 'recruitment'], 'warnings' => ['Surat teguran & SP', 'legal']];

        return array_filter($all, fn ($r) => Access::can($r[1]));
    }

    public function index(Request $r)
    {
        $types = $this->types();
        $r->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'type' => 'nullable|in:'.implode(',', array_keys($types)), 'department' => 'nullable|exists:departments,id']);
        $type = $r->input('type', array_key_first($types));
        $from = $r->input('from', now()->startOfMonth()->toDateString());
        $to = $r->input('to', now()->endOfMonth()->toDateString());
        [$headers,$rows] = $this->dataset($type, $from, $to, $r->integer('department'));

        $recruitmentAnalytics = $type === 'recruitment' ? $this->recruitmentAnalytics($rows) : null;
        return view('reports', compact('types', 'type', 'from', 'to', 'headers', 'rows', 'recruitmentAnalytics') + ['departments' => DB::table('departments')->orderBy('name')->get()]);
    }

    private function recruitmentAnalytics($rows): array
    {
        $platforms = $rows->groupBy(fn ($row) => $row[5] ?: 'Belum diisi')->map->count()->sortDesc();
        return [
            'total' => $rows->count(),
            'present' => $rows->filter(fn ($row) => $row[7] === 'HADIR')->count(),
            'absent' => $rows->filter(fn ($row) => $row[7] === 'TIDAK')->count(),
            'accepted' => $rows->filter(fn ($row) => $row[9] === 'DITERIMA')->count(),
            'rejected' => $rows->filter(fn ($row) => $row[9] === 'DITOLAK')->count(),
            'pending' => $rows->filter(fn ($row) => !in_array($row[9], ['DITERIMA', 'DITOLAK'], true))->count(),
            'chart' => ['labels' => $platforms->keys()->values(), 'values' => $platforms->values(), 'label' => 'Jumlah kandidat'],
        ];
    }

    private function dataset(string $type, string $from, string $to, int $department = 0): array
    {
        abort_unless(isset($this->types()[$type]), 403);
        $ids = Access::employees()->when($department, fn ($q) => $q->where('department_id', $department))->select('id');
        switch ($type) {
            case 'workforce':$headers = ['ID', 'Nama', 'NIK', 'NPWP', 'BPJS Kesehatan', 'BPJS Ketenagakerjaan', 'Jenis kelamin', 'Departemen', 'Jabatan', 'Kontrak', 'Bergabung', 'Keluar', 'Status'];
                $rows = Employee::with(['department', 'position'])->whereIn('id', $ids)->where('joined_at', '<=', $to)->get()->map(fn ($e) => [$e->employee_number, $e->name, $e->nik ?? '-', $e->npwp ?? '-', $e->bpjs_health ?? '-', $e->bpjs_labor ?? '-', $e->gender, $e->department->name, $e->position->name, $e->employment_type, $e->joined_at->toDateString(), $e->ended_at?->toDateString() ?? '-', $e->status]);
                break;
            case 'employees':$headers = ['ID', 'Nama', 'Departemen', 'Jabatan', 'Status', 'Bergabung'];
                $rows = Employee::with(['department', 'position'])->whereIn('id', $ids)->where('joined_at', '<=', $to)->get()->map(fn ($e) => [$e->employee_number, $e->name, $e->department->name, $e->position->name, $e->status, $e->joined_at->toDateString()]);
                break;
            case 'attendance':$headers = ['Tanggal', 'ID', 'Nama', 'Status', 'Masuk', 'Pulang', 'Terlambat (menit)'];
                $rows = DB::table('attendances as a')->join('employees as e', 'e.id', '=', 'a.employee_id')->whereIn('e.id', $ids)->whereBetween('date', [$from, $to])->orderBy('date')->get()->map(fn ($a) => [$a->date, $a->employee_number, $a->name, $a->status, $a->clock_in ?? '-', $a->clock_out ?? '-', $a->late_minutes]);
                break;
            case 'payroll':case 'government':
                $items = PayrollItem::with(['period', 'employee'])->whereIn('employee_id', $ids)->whereHas('period', fn ($q) => $q->whereBetween('month', [substr($from, 0, 7), substr($to, 0, 7)])->whereNotNull('approved_at'))->get();
                if ($type === 'payroll') {
                    $headers = ['Periode', 'ID', 'Nama', 'Bruto', 'Potongan', 'PPh 21', 'Neto', 'Status', 'Referensi pembayaran'];
                    $rows = $items->map(fn ($i) => [$i->period->month, $i->breakdown['number'], $i->breakdown['name'], (float) $i->gross, (float) $i->deductions, (float) $i->tax, (float) $i->net, $i->period->status, $i->period->payment_reference ?? '-']);
                } else {
                    $headers = ['Periode', 'ID', 'Nama', 'PTKP', 'Bruto pajak', 'BPJS Kes. karyawan', 'JHT karyawan', 'JP karyawan', 'BPJS Kes. perusahaan', 'JKK', 'JKM', 'JHT perusahaan', 'JP perusahaan', 'PPh 21', 'NIK', 'NPWP', 'BPJS Kesehatan', 'BPJS Ketenagakerjaan'];
                    $rows = $items->map(fn ($i) => [$i->period->month, $i->breakdown['number'], $i->breakdown['name'], $i->breakdown['tax_status'], $i->breakdown['taxable_gross'], $i->breakdown['health'], $i->breakdown['jht'], $i->breakdown['jp'], $i->breakdown['employer_health'], $i->breakdown['jkk'], $i->breakdown['jkm'], $i->breakdown['employer_jht'], $i->breakdown['employer_jp'], (float) $i->tax, $i->employee->nik ?? '-', $i->employee->npwp ?? '-', $i->employee->bpjs_health ?? '-', $i->employee->bpjs_labor ?? '-']);
                }break;
            case 'compliance':$headers = ['Administrasi', 'Frekuensi', 'Periode', 'Mulai pelaporan', 'Tenggat', 'Status', 'Tanggal lapor', 'Referensi'];
                $rows = DB::table('compliance_reports')->whereBetween('deadline', [$from, $to])->orderBy('deadline')->get()->map(fn ($r) => [$r->type, GovernmentReportingSchedule::TYPES[$r->type] ?? '-', $r->period, $r->opens_at ?? '-', $r->deadline, $r->status, $r->reported_at ?? '-', $r->reference ?? '-']);
                break;
            case 'contracts':$headers = ['ID', 'Karyawan', 'Nomor', 'Jenis', 'Mulai', 'Berakhir', 'Status'];
                $rows = DB::table('contracts as c')->join('employees as e', 'e.id', '=', 'c.employee_id')->whereIn('e.id', $ids)->where('start_date', '<=', $to)->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $from))->get()->map(fn ($c) => [$c->employee_number, $c->name, $c->number, $c->type, $c->start_date, $c->end_date ?? '-', $c->status]);
                break;
            case 'warnings':$headers = ['Nomor surat', 'Karyawan', 'Jenis surat', 'Tanggal', 'Status', 'Potongan SP (Rp)', 'Bulan payroll'];
                $rows = DB::table('disciplinary_letters as w')->join('employees as e', 'e.id', '=', 'w.employee_id')->whereBetween('w.date', [$from, $to])->when($department, fn ($q) => $q->where('e.department_id', $department))->orderBy('w.date')->get(['w.*', 'e.name as employee_name'])->map(fn ($w) => [$w->number, $w->employee_name, $w->type, $w->date, $w->status, (float)$w->deduction_amount, $w->payroll_month ?? '-']);
                break;
            case 'legal':$headers = ['Dokumen / kegiatan', 'Jenis', 'Nomor', 'Instansi', 'Terbit', 'Berlaku sampai', 'Tenggat', 'Penanggung jawab', 'Status', 'Kegiatan', 'Kendala', 'Tindak lanjut'];
                $rows = DB::table('legal_reports')->whereBetween('deadline', [$from, $to])->get()->map(fn ($l) => [$l->title, $l->type, $l->number, $l->issuer, $l->issued_at, $l->expires_at, $l->deadline, $l->responsible, $l->status, $l->activity, $l->obstacles, $l->follow_up]);
                break;
            case 'performance':$headers = ['ID', 'Nama', 'Periode', 'KPI', 'Target', 'Realisasi', 'Satuan', 'Bobot (%)', 'Skor', 'Kontribusi nilai', 'Status', 'Bukti', 'Diverifikasi'];
                $rows = DB::table('performance_reviews as p')->join('employees as e', 'e.id', '=', 'p.employee_id')->whereIn('e.id', $ids)->whereBetween('p.period', [substr($from, 0, 7), substr($to, 0, 7)])->get()->map(fn ($p) => [$p->employee_number, $p->name, $p->period, $p->kpi, $p->target, $p->actual, $p->unit, $p->weight, $p->score, round($p->score*$p->weight/100,2), $p->status, $p->evidence, $p->verified_at]);
                break;
            default:$headers = ApplicantSpreadsheet::HEADERS;
                $rows = DB::table('applicants as a')->leftJoin('vacancies as v', 'v.id', '=', 'a.vacancy_id')
                    ->whereBetween(DB::raw('COALESCE(a.call_date, DATE(a.created_at))'), [$from, $to])
                    ->when($department, fn ($q) => $q->where('v.department_id', $department))
                    ->orderBy('a.id')->select('a.*', DB::raw("COALESCE(NULLIF(a.division, ''), v.title) as division"))->get()
                    ->map(fn ($candidate, $index) => app(ApplicantSpreadsheet::class)->values((array)$candidate, $index + 1));
        }

return [$headers, $rows];
    }

    public function export(Request $r, string $format)
    {
        abort_unless(in_array($format, ['xlsx', 'pdf']), 404);
        $d = $r->validate(['type' => 'required|in:'.implode(',', array_keys($this->types())), 'from' => 'required|date', 'to' => 'required|date|after_or_equal:from', 'department' => 'nullable|exists:departments,id']);
        [$headers,$rows] = $this->dataset($d['type'], $d['from'], $d['to'], $r->integer('department'));
        $title = $this->types()[$d['type']][0];
        Activity::log('Export '.$format, $title);
        if ($format === 'pdf') {
            return Pdf::loadView('pdf.report', compact('headers', 'rows', 'title', 'd') + ['company' => DB::table('company_settings')->first()])->setPaper('a4', 'landscape')->download('laporan-'.$d['type'].'.pdf');
        }

        return response()->streamDownload(function () use ($headers, $rows) {
            $sheet = new Spreadsheet;
            $sheet->getActiveSheet()->fromArray($headers, null, 'A1');
            $index = 2;
            foreach ($rows as $row) {
                foreach (array_values($row) as $col => $value) {
                    $sheet->getActiveSheet()->setCellValueExplicit([$col + 1, $index], $value, is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }$index++;
            }$sheet->getActiveSheet()->getStyle('A1:'.$sheet->getActiveSheet()->getHighestColumn().'1')->getFont()->setBold(true);
            (new Xlsx($sheet))->save('php://output');
        }, 'laporan-'.$d['type'].'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
