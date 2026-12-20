<?php

namespace App\Http\Controllers;

use App\Services\Activity;
use App\Services\ApplicantSpreadsheet;
use App\Support\Access;
use App\Support\ApplicantData;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ApplicantSpreadsheetController extends Controller
{
    public function index()
    {
        abort_unless(Access::can('recruitment', true), 403);
        return view('modules.applicant-import');
    }

    public function preview(Request $request, ApplicantSpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv,txt|max:5120']);
        $rows = $spreadsheet->read($request->file('file'));
        $token = (string)Str::uuid();
        $path = 'recruitment-imports/'.$token.'.json';
        abort_unless(Storage::disk('local')->put($path, json_encode($rows, JSON_THROW_ON_ERROR)), 500, 'Pratinjau gagal disimpan.');
        $previous = $request->session()->get('applicant_import');
        if ($previous && !empty($previous['path'])) Storage::disk('local')->delete($previous['path']);
        $request->session()->put('applicant_import', ['token' => $token, 'path' => $path, 'user_id' => auth()->id(), 'expires_at' => time() + 3600]);
        return redirect()->route('applicants.import.review', $token);
    }

    private function rows(Request $request, string $token): array
    {
        $preview = $request->session()->get('applicant_import');
        if (!$preview || !hash_equals($preview['token'], $token) || $preview['user_id'] !== auth()->id()) abort(404);
        if ($preview['expires_at'] < time() || !Storage::disk('local')->exists($preview['path'])) {
            Storage::disk('local')->delete($preview['path']);
            $request->session()->forget('applicant_import');
            throw new HttpResponseException(redirect()->route('applicants.import')->withErrors(['file' => 'Pratinjau sudah kedaluwarsa. Silakan unggah file kembali.']));
        }
        return json_decode(Storage::disk('local')->get($preview['path']), true, flags: JSON_THROW_ON_ERROR);
    }

    public function review(Request $request, string $token, ApplicantSpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $rows = $spreadsheet->annotate($this->rows($request, $token));
        $errorCount = count(array_filter($rows, fn ($row) => count($row['errors']) > 0));
        $duplicates = count(array_filter($rows, fn ($row) => $row['existing_id'] || $row['duplicate_line']));
        return view('modules.applicant-import', compact('rows', 'token', 'errorCount', 'duplicates', 'spreadsheet'));
    }

    public function store(Request $request, string $token, ApplicantSpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment', true), 403);
        $request->validate(['update_existing' => 'nullable|boolean']);
        $counts = $spreadsheet->save($this->rows($request, $token), $request->boolean('update_existing'));
        Storage::disk('local')->delete($request->session()->get('applicant_import.path'));
        $request->session()->forget('applicant_import');
        return redirect()->route('modules.index', 'applicants')->with('success', 'Import selesai: '.$counts['added'].' kandidat baru, '.$counts['updated'].' diperbarui, '.$counts['skipped'].' dilewati.');
    }

    public function export(Request $request, ApplicantSpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment'), 403);
        $rows = ApplicantData::query($request)->orderBy('applicants.id')->get();
        Activity::log('Export Excel kandidat', 'Rekrutmen');
        return $this->download($spreadsheet, $rows, false, 'data-kandidat-'.now()->format('Y-m-d').'.xlsx');
    }

    public function template(ApplicantSpreadsheet $spreadsheet)
    {
        abort_unless(Access::can('recruitment'), 403);
        return $this->download($spreadsheet, [], true, 'template-kandidat.xlsx');
    }

    private function download(ApplicantSpreadsheet $spreadsheet, iterable $rows, bool $template, string $filename)
    {
        return response()->streamDownload(function () use ($spreadsheet, $rows, $template) {
            $workbook = $spreadsheet->workbook($rows, $template);
            try { (new Xlsx($workbook))->save('php://output'); }
            finally { $workbook->disconnectWorksheets(); }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
