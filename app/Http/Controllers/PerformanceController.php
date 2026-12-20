<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\Activity;
use App\Services\PerformanceService;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PerformanceController extends Controller
{
    public function index(Request $r)
    {
        $d = $r->validate(['period' => 'nullable|date_format:Y-m', 'employee_id' => 'nullable|integer']);
        $employees = Access::employees()->orderBy('name')->get();
        $employee = isset($d['employee_id']) ? $employees->firstWhere('id', $d['employee_id']) : $employees->first();
        abort_if(isset($d['employee_id']) && !$employee, 403);
        $period = $d['period'] ?? now()->format('Y-m');
        $rows = $employee ? app(PerformanceService::class)->rows($employee->id, $period)->get() : collect();
        $history = DB::table('performance_reviews')->whereIn('employee_id', $employees->pluck('id'))->where('status', 'Historis')->limit(50)->get();

        return view('performance', compact('employees', 'employee', 'period', 'rows', 'history'));
    }

    public function initialize(Request $r, PerformanceService $service)
    {
        abort_unless(auth()->user()->role === 'manager', 403);
        $d = $r->validate(['employee_id' => 'required|integer|exists:employees,id', 'period' => 'required|date_format:Y-m']);
        Access::assertEmployee($d['employee_id']);
        abort_if((int) $d['employee_id'] === (int) auth()->user()->employee_id, 403);
        // Targets are agreed before work starts; retrospective targets would undermine the score.
        abort_if($d['period'] < now()->format('Y-m'), 422, 'Penilaian baru hanya dapat disiapkan untuk periode berjalan atau mendatang.');
        DB::transaction(function () use ($d, $service) {
            $employee = Employee::whereKey($d['employee_id'])->lockForUpdate()->firstOrFail();
            abort_if($service->rows($employee->id, $d['period'])->exists(), 422, 'Penilaian periode ini sudah tersedia.');
            $indicators = DB::table('kpi_indicators')->where('position_id', $employee->position_id)->where('status', 'Aktif')->orderBy('id')->lockForUpdate()->get();
            $service->assertWeights($indicators);
            foreach ($indicators as $i) {
                DB::table('performance_reviews')->insert([
                    'employee_id' => $employee->id, 'period' => $d['period'], 'indicator_id' => $i->id, 'kpi' => $i->name, 'unit' => $i->unit, 'direction' => $i->direction, 'target' => $i->target, 'weight' => $i->weight, 'evidence_rule' => $i->evidence_rule, 'actual' => 0, 'score' => 0, 'category' => 'KPI', 'status' => 'Draft', 'reviewer_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            Activity::log('Menetapkan target KPI '.$d['period'], 'performance', $employee->id);
            Activity::notify([], 'Target KPI '.$d['period'].' telah ditetapkan', '/data/performance?period='.$d['period'], $employee->id);
        });

        return back()->with('success', 'Target dan bobot disalin dari indikator jabatan. Perubahan master tidak mengubah target periode ini.');
    }

    public function update(Request $r, int $id, PerformanceService $service)
    {
        abort_unless(auth()->user()->role === 'manager', 403);
        $d = $r->validate(['actual' => 'required|numeric|min:0|max:999999999', 'evidence' => 'required|string|max:10000', 'notes' => 'nullable|string|max:10000', 'file_path' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120']);
        $path = null;
        try {
            DB::transaction(function () use ($r, $d, $id, $service, &$path) {
                $candidate = DB::table('performance_reviews')->find($id);
                abort_unless($candidate, 404);
                Employee::whereKey($candidate->employee_id)->lockForUpdate()->firstOrFail();
                $row = DB::table('performance_reviews')->where('id', $id)->lockForUpdate()->first();
                Access::assertEmployee($row->employee_id);
                abort_if((int) $row->employee_id === (int) auth()->user()->employee_id, 403);
                abort_unless($row->status === 'Draft', 422, 'Penilaian sudah diajukan atau diverifikasi.');
                unset($d['file_path']);
                if ($r->hasFile('file_path')) {
                    $path = $r->file('file_path')->store('performance', 'local');
                    $d['file_path'] = $path;
                }
                $d['score'] = $service->score($row->direction, $row->target, $d['actual']);
                DB::table('performance_reviews')->where('id', $id)->update($d + ['reviewer_id' => auth()->id(), 'updated_at' => now()]);
                Activity::log('Mengisi realisasi KPI', 'performance', $id);
            });
        } catch (\Throwable $e) {
            if ($path) { Storage::disk('local')->delete($path); }
            throw $e;
        }

        return back()->with('success', 'Realisasi tersimpan dan skor dihitung otomatis.');
    }

    public function action(Request $r, PerformanceService $service)
    {
        $d = $r->validate(['employee_id' => 'required|integer|exists:employees,id', 'period' => 'required|date_format:Y-m', 'action' => 'required|in:submit,verify,return', 'note' => 'nullable|string|max:2000']);
        abort_unless(auth()->user()->role === ($d['action'] === 'submit' ? 'manager' : 'spv_hrd'), 403);
        Access::assertEmployee($d['employee_id']);
        abort_if((int) $d['employee_id'] === (int) auth()->user()->employee_id, 403);
        if ($d['action'] !== 'submit') { $r->validate(['note' => 'required|string|max:2000']); }
        DB::transaction(function () use ($d, $service) {
            Employee::whereKey($d['employee_id'])->lockForUpdate()->firstOrFail();
            $query = $service->rows($d['employee_id'], $d['period']);
            $rows = (clone $query)->lockForUpdate()->get();
            $service->assertWeights($rows);
            $expected = $d['action'] === 'submit' ? 'Draft' : 'Menunggu verifikasi HRD';
            abort_unless($rows->every(fn ($row) => $row->status === $expected), 422, 'Tahap penilaian tidak sesuai.');
            if ($d['action'] === 'submit') {
                abort_unless($rows->every(fn ($row) => !empty($row->evidence)), 422, 'Lengkapi bukti realisasi seluruh indikator.');
                $query->update(['status' => 'Menunggu verifikasi HRD', 'submitted_at' => now(), 'verification_note' => null, 'updated_at' => now()]);
                Activity::notify(['spv_hrd'], 'Verifikasi KPI '.$d['period'], '/data/performance?employee_id='.$d['employee_id'].'&period='.$d['period']);
            } else {
                abort_if($rows->contains(fn ($row) => (int) $row->reviewer_id === (int) auth()->id()), 403, 'Penilai dan verifier harus berbeda.');
                $query->update(['status' => $d['action'] === 'verify' ? 'Terverifikasi' : 'Draft', 'verified_by' => $d['action'] === 'verify' ? auth()->id() : null, 'verified_at' => $d['action'] === 'verify' ? now() : null, 'verification_note' => $d['note'], 'updated_at' => now()]);
                Activity::notify([], 'KPI '.$d['period'].($d['action'] === 'verify' ? ' terverifikasi' : ' perlu revisi'), '/data/performance?period='.$d['period'], $d['employee_id']);
                if ($d['action'] === 'return') {
                    Activity::notify([], 'Revisi KPI '.$d['period'], '/data/performance?employee_id='.$d['employee_id'].'&period='.$d['period'], Employee::findOrFail($d['employee_id'])->manager_id);
                }
            }
            Activity::log('KPI: '.$d['action'].' '.$d['period'], 'performance', $d['employee_id']);
        });

        return back()->with('success', 'Tahap penilaian berhasil diperbarui.');
    }

    public function file(int $id)
    {
        $row = DB::table('performance_reviews')->find($id);
        abort_unless($row, 404);
        Access::assertEmployee($row->employee_id);
        abort_unless($row->file_path && Storage::disk('local')->exists($row->file_path), 404);

        return Storage::disk('local')->download($row->file_path);
    }
}
