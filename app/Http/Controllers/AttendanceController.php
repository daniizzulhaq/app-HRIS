<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Services\Activity;
use App\Services\PayrollService;
use App\Support\Access;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    public function validateMonth(Request $r, PayrollService $service)
    {
        abort_unless(auth()->user()->role === 'spv_hrd', 403);
        $d = $r->validate(['month' => 'required|date_format:Y-m']);
        DB::transaction(function () use ($d, $service) {
            $p = $service->mutableMonth($d['month']);
            $service->validateAttendance($p);
        });

        return back()->with('success', 'Rekap kehadiran telah divalidasi.');
    }

    public function index(Request $r)
    {
        $d = $r->validate(['month' => 'nullable|date_format:Y-m']);
        $month = $d['month'] ?? now()->format('Y-m');
        $q = DB::table('attendances')->join('employees', 'employees.id', '=', 'attendances.employee_id')->whereIn('employees.id', Access::employees()->select('id'))->where('date', 'like', $month.'%');
        if ($r->filled('q')) {
            $q->where('employees.name', 'like', '%'.mb_substr($r->string('q')->toString(), 0, 100).'%');
        }
        $stats = (clone $q)->selectRaw('COUNT(*) total, SUM(attendances.status = ?) present, SUM(late_minutes > 0) late, SUM(attendances.status = ?) absent', ['Hadir', 'Alpa'])->first();
        $rows = $q->select('attendances.*', 'employees.name', 'employees.employee_number')->orderByDesc('date')->orderBy('name')->paginate(15)->withQueryString();
        $today = DB::table('attendances')->where('employee_id', auth()->user()->employee_id)->whereDate('date', today())->first();

        return view('attendance', compact('rows', 'stats', 'month', 'today') + ['employees' => Access::employees()->orderBy('name')->get(), 'period' => PayrollPeriod::where('month', $month)->first()]);
    }

    public function clock(Request $r, PayrollService $service)
    {
        abort_unless(auth()->user()->employee_id, 403, 'Akun belum terhubung ke data karyawan.');
        $e = Employee::findOrFail(auth()->user()->employee_id);
        abort_unless($e->status === 'Aktif' && $e->joined_at->lte(today()) && (! $e->ended_at || $e->ended_at->gte(today())), 422, 'Status karyawan tidak aktif.');
        $r->validate(['action' => 'required|in:in,out']);
        DB::transaction(function () use ($r, $service, $e) {
            // Lock employee so two clock-in requests cannot insert duplicate rows.
            Employee::whereKey($e->id)->lockForUpdate()->first();
            $open = DB::table('attendances')->where('employee_id', $e->id)->whereNotNull('clock_in')->whereNull('clock_out')->where('status', 'Hadir')->orderByDesc('date')->first();
            $date = $r->action === 'out' && $open ? $open->date : today()->toDateString();
            $service->mutableMonth(substr($date, 0, 7));
            $q = DB::table('attendances')->where('employee_id', $e->id)->where('date', $date);
            $a = $q->first();
            if ($r->action === 'in') {
                abort_if($open || $a, 422, 'Absensi sudah tercatat. Hubungi HRD untuk koreksi.');
                $shift = DB::table('shifts')->find($e->shift_id);
                $scheduled = Carbon::parse($date.' '.$shift->start_time)->addMinutes($shift->grace_minutes);
                $late = max(0, (int) $scheduled->diffInMinutes(now(), false));
                DB::table('attendances')->insert(['employee_id' => $e->id, 'date' => $date, 'clock_in' => now(), 'late_minutes' => $late, 'status' => 'Hadir', 'created_at' => now(), 'updated_at' => now()]);
            } else {
                abort_unless($a && $a->clock_in && ! $a->clock_out, 422, 'Tidak ada absensi masuk yang terbuka.');
                abort_if(Carbon::parse($a->clock_in)->diffInHours(now()) > 24, 422, 'Absensi terbuka lebih dari 24 jam. Hubungi HRD untuk koreksi.');
                $q->update(['clock_out' => now(), 'updated_at' => now()]);
            }
            Activity::log($r->action === 'in' ? 'Absensi masuk' : 'Absensi pulang', 'Absensi', $e->id);
        });

        return back()->with('success', 'Absensi berhasil dicatat.');
    }

    public function store(Request $r, PayrollService $service)
    {
        abort_unless(Access::can('attendance', true), 403);
        $d = $r->validate(['employee_id' => 'required|exists:employees,id', 'date' => 'required|date|before_or_equal:today', 'clock_in' => 'nullable|date', 'clock_out' => 'nullable|date|after:clock_in', 'status' => 'required|in:Hadir,Alpa,Cuti,Izin,Sakit', 'notes' => 'required|string|max:2000']);
        if ($d['status'] === 'Hadir') {
            $r->validate(['clock_in' => 'required|date', 'clock_out' => 'required|date|after:clock_in']);
        }
        $e = Employee::findOrFail($d['employee_id']);
        $date = Carbon::parse($d['date']);
        abort_if($date->lt($e->joined_at) || ($e->ended_at && $date->gt($e->ended_at)), 422, 'Tanggal berada di luar masa kerja karyawan.');
        if (! empty($d['clock_in'])) {
            abort_if(Carbon::parse($d['clock_in'])->toDateString() !== $d['date'], 422, 'Tanggal masuk harus sama dengan tanggal absensi.');
        }
        if (! empty($d['clock_out'])) {
            abort_if(Carbon::parse($d['clock_in'])->diffInHours(Carbon::parse($d['clock_out'])) > 24, 422, 'Durasi absensi maksimal 24 jam.');
        }
        DB::transaction(function () use ($d, $service, $e) {
            $service->mutableMonth(substr($d['date'], 0, 7));
            $leave = DB::table('leave_requests')->where('employee_id', $e->id)->whereIn('status', ['Terverifikasi', 'Disetujui'])->where('type', '!=', 'Lembur')->where('start_date', '<=', $d['date'])->where('end_date', '>=', $d['date'])->first();
            abort_if(in_array($d['status'], ['Cuti', 'Izin', 'Sakit']) && (!$leave || $leave->type !== $d['status']), 422, 'Status cuti / izin / sakit memerlukan pengajuan yang sudah diverifikasi HRD.');
            abort_if($leave && $leave->type !== $d['status'], 422, 'Status bertentangan dengan pengajuan yang sudah diverifikasi.');
            $shift = DB::table('shifts')->find($e->shift_id);
            $late = $d['status'] === 'Hadir' ? max(0, (int) Carbon::parse($d['date'].' '.$shift->start_time)->addMinutes($shift->grace_minutes)->diffInMinutes(Carbon::parse($d['clock_in']), false)) : 0;
            DB::table('attendances')->updateOrInsert(['employee_id' => $d['employee_id'], 'date' => $d['date']], $d + ['late_minutes' => $late, 'created_at' => now(), 'updated_at' => now()]);
            Activity::log('Koreksi absensi: '.$d['notes'],'Absensi',$e->id);
        });

        return back()->with('success','Rekap kehadiran berhasil disimpan.');
    }
}
