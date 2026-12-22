<?php

namespace App\Http\Controllers;

use App\Services\Activity;
use App\Services\RecruitmentReport;
use App\Support\Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class RecruitmentReportController extends Controller
{
    public function index()
    {
        abort_unless(Access::can('recruitment'), 403);
        $reports = DB::table('recruitment_reports')->leftJoin('users', 'users.id', '=', 'recruitment_reports.imported_by')
            ->select('recruitment_reports.*', 'users.name as imported_by_name')->orderByDesc('period')->get()
            ->map(function ($report) {
                $report->totals = RecruitmentReport::totals(json_decode($report->data, true));
                return $report;
            });
        return view('modules.recruitment-reports', compact('reports'));
    }

    public function preview(Request $request, RecruitmentReport $report)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $data = $request->validate(['file' => 'required|file|mimes:xlsx,xls|max:5120', 'month' => 'nullable|date_format:Y-m']);
        $month = !empty($data['month']) ? CarbonImmutable::createFromFormat('!Y-m', $data['month']) : null;
        $preview = $report->read($request->file('file'), $month) + ['file_name' => mb_substr($request->file('file')->getClientOriginalName(), 0, 255)];
        $token = (string)Str::uuid();
        $path = 'recruitment-imports/report-'.$token.'.json';
        abort_unless(Storage::disk('local')->put($path, json_encode($preview, JSON_THROW_ON_ERROR)), 500, 'Pratinjau gagal disimpan.');
        $previous = $request->session()->get('recruitment_report_import');
        if ($previous && !empty($previous['path'])) Storage::disk('local')->delete($previous['path']);
        $request->session()->put('recruitment_report_import', ['token' => $token, 'path' => $path, 'user_id' => auth()->id(), 'expires_at' => time() + 3600]);
        return redirect()->route('recruitment-reports.review', $token);
    }

    private function pending(Request $request, string $token): array
    {
        $pending = $request->session()->get('recruitment_report_import');
        if (!$pending || !hash_equals($pending['token'], $token) || $pending['user_id'] !== auth()->id()) abort(404);
        if ($pending['expires_at'] < time() || !Storage::disk('local')->exists($pending['path'])) {
            Storage::disk('local')->delete($pending['path']);
            $request->session()->forget('recruitment_report_import');
            throw new HttpResponseException(redirect()->route('recruitment-reports.index')->withErrors(['file' => 'Pratinjau sudah kedaluwarsa. Silakan unggah file kembali.']));
        }
        return json_decode(Storage::disk('local')->get($pending['path']), true, flags: JSON_THROW_ON_ERROR);
    }

    public function review(Request $request, string $token)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $preview = $this->pending($request, $token);
        $exists = DB::table('recruitment_reports')->where('period', $preview['period'])->exists();
        return $this->index()->with(compact('preview', 'token', 'exists'));
    }

    public function store(Request $request, string $token, RecruitmentReport $report)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $request->validate(['replace' => 'nullable|boolean']);
        $result = $report->save($this->pending($request, $token), $request->boolean('replace'));
        Storage::disk('local')->delete($request->session()->get('recruitment_report_import.path'));
        $request->session()->forget('recruitment_report_import');
        return redirect()->route('recruitment-reports.index')->with('success', $result === 'updated' ? 'Laporan recruitment diganti dengan file baru.' : 'Laporan recruitment berhasil diimport.');
    }

    public function destroy(int $id)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $period = DB::table('recruitment_reports')->where('id', $id)->value('period');
        abort_unless($period, 404);
        DB::table('recruitment_reports')->where('id', $id)->delete();
        Activity::log('Menghapus laporan recruitment '.CarbonImmutable::parse($period)->locale('id')->translatedFormat('F Y'), 'Rekrutmen');
        return redirect()->route('recruitment-reports.index')->with('success', 'Laporan recruitment dihapus. Export bulan tersebut kembali memakai data kandidat.');
    }

    public function export(Request $request, RecruitmentReport $report)
    {
        abort_unless(Access::can('recruitment'), 403);
        $month = $this->month($request);
        Activity::log('Export laporan recruitment '.$month->format('Y-m'), 'Rekrutmen');
        return $this->download($report->workbook($month), 'laporan-recruitment-'.$month->format('Y-m').'.xlsx');
    }

    public function template(Request $request, RecruitmentReport $report)
    {
        abort_unless(Access::can('recruitment'), 403);
        $month = $this->month($request);
        return $this->download($report->workbook($month, RecruitmentReport::empty(), true), 'template-laporan-recruitment.xlsx');
    }

    private function month(Request $request): CarbonImmutable
    {
        $data = $request->validate(['month' => 'nullable|date_format:Y-m']);
        return CarbonImmutable::createFromFormat('!Y-m', $data['month'] ?? now()->format('Y-m'));
    }

    private function download($workbook, string $filename)
    {
        return response()->streamDownload(function () use ($workbook) {
            try { (new Xlsx($workbook))->save('php://output'); }
            finally { $workbook->disconnectWorksheets(); }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
