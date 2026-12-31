<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Services\Activity;
use App\Services\AttendanceVerification;
use App\Services\PayrollService;
use App\Support\Access;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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

        $queue = AttendanceVerification::queue()->limit(200)->get()->each(fn ($row) => $row->stage = AttendanceVerification::stage($row));
        $locations = DB::table('attendance_locations')->where('status', 'Aktif')->count();

        return view('attendance', compact('rows', 'stats', 'month', 'today', 'queue', 'locations') + ['employees' => Access::employees()->orderBy('name')->get(), 'period' => PayrollPeriod::where('month', $month)->first()]);
    }

    public function clock(Request $r, PayrollService $service)
    {
        abort_unless(auth()->user()->employee_id, 403, 'Akun belum terhubung ke data karyawan.');
        $e = Employee::findOrFail(auth()->user()->employee_id);
        abort_unless($e->status === 'Aktif' && $e->joined_at->lte(today()) && (! $e->ended_at || $e->ended_at->gte(today())), 422, 'Status karyawan tidak aktif.');
        $d = $r->validate([
            'action' => 'required|in:in,out',
            'photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:6144',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0|max:100000',
        ], ['photo.required' => 'Ambil foto selfie terlebih dahulu.', 'latitude.required' => 'Lokasi tidak terbaca. Izinkan akses lokasi pada browser lalu coba lagi.', 'longitude.required' => 'Lokasi tidak terbaca. Izinkan akses lokasi pada browser lalu coba lagi.']);
        $nearest = AttendanceVerification::nearest((float) $d['latitude'], (float) $d['longitude']);
        abort_unless($nearest, 422, 'Lokasi kantor untuk absensi belum diatur HRD.');
        if ($nearest['distance'] > $nearest['location']->radius) {
            Activity::log('Absensi ditolak: di luar area kantor ('.$nearest['distance'].' m dari '.$nearest['location']->name.')', 'Absensi', $e->id);

            return back()->withErrors(['location' => 'Absensi ditolak: Anda berada di luar area kantor ('.number_format($nearest['distance'], 0, ',', '.').' m dari '.$nearest['location']->name.', batas '.$nearest['location']->radius.' m).']);
        }
        $side = $d['action'];
        $path = $r->file('photo')->storeAs('attendance/'.now()->format('Y-m'), Str::uuid().'.'.$r->file('photo')->extension(), 'local');
        $geo = ['photo_'.$side => $path, 'lat_'.$side => $d['latitude'], 'lng_'.$side => $d['longitude'], 'accuracy_'.$side => isset($d['accuracy']) ? (int) round($d['accuracy']) : null, 'distance_'.$side => $nearest['distance']];
        try {
            DB::transaction(function () use ($side, $service, $e, $geo, $nearest) {
                // Lock employee so two clock-in requests cannot insert duplicate rows.
                Employee::whereKey($e->id)->lockForUpdate()->first();
                $open = DB::table('attendances')->where('employee_id', $e->id)->whereNotNull('clock_in')->whereNull('clock_out')->where('status', 'Hadir')->orderByDesc('date')->first();
                $date = $side === 'out' && $open ? $open->date : today()->toDateString();
                $service->mutableMonth(substr($date, 0, 7));
                $q = DB::table('attendances')->where('employee_id', $e->id)->where('date', $date);
                $a = $q->first();
                if ($side === 'in') {
                    abort_if($open || $a, 422, 'Absensi sudah tercatat. Hubungi HRD untuk koreksi.');
                    $shift = DB::table('shifts')->find($e->shift_id);
                    $scheduled = Carbon::parse($date.' '.$shift->start_time)->addMinutes($shift->grace_minutes);
                    $late = max(0, (int) $scheduled->diffInMinutes(now(), false));
                    $approver = AttendanceVerification::approverFor($e);
                    DB::table('attendances')->insert($geo + ['employee_id' => $e->id, 'date' => $date, 'clock_in' => now(), 'late_minutes' => $late, 'status' => 'Hadir', 'location_id' => $nearest['location']->id,
                        'approver_employee_id' => $approver, 'verification' => AttendanceVerification::initial($e->id, $approver), 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    abort_unless($a && $a->clock_in && ! $a->clock_out, 422, 'Tidak ada absensi masuk yang terbuka.');
                    abort_if(Carbon::parse($a->clock_in)->diffInHours(now()) > 24, 422, 'Absensi terbuka lebih dari 24 jam. Hubungi HRD untuk koreksi.');
                    $q->update($geo + ['clock_out' => now(), 'updated_at' => now()]);
                    if (in_array($a->verification, [AttendanceVerification::LEADER, AttendanceVerification::DIRECTOR], true) && $a->approver_employee_id) {
                        Activity::notify([], 'Persetujuan absensi '.$e->name.' '.$date, '/attendance', $a->approver_employee_id);
                    } elseif ($a->verification === AttendanceVerification::SPV) {
                        Activity::notify(['spv_hrd'], 'Persetujuan absensi '.$e->name.' '.$date, '/attendance');
                    } elseif ($a->verification === AttendanceVerification::PAYROLL) {
                        Activity::notify(['hrd_payroll'], 'Verifikasi absensi '.$e->name.' '.$date, '/attendance');
                    }
                }
                Activity::log($side === 'in' ? 'Absensi masuk' : 'Absensi pulang', 'Absensi', $e->id);
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return back()->with('success', 'Absensi berhasil dicatat dan menunggu persetujuan.');
    }

    /** Persetujuan absensi sesuai jalur karyawan, staf/pimpinan, atau SPV HRD. */
    public function review(Request $r, PayrollService $service)
    {
        $d = $r->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer', 'decision' => 'required|in:approve,reject', 'note' => 'nullable|required_if:decision,reject|string|max:2000'],
            ['ids.required' => 'Pilih absensi yang akan diproses.', 'note.required_if' => 'Tulis alasan penolakan.']);
        $done = 0;
        DB::transaction(function () use ($d, $service, &$done) {
            foreach (DB::table('attendances')->whereIn('id', $d['ids'])->lockForUpdate()->get() as $row) {
                $stage = AttendanceVerification::stage($row);
                if (! $stage) {
                    continue;
                }
                $service->mutableMonth(substr($row->date, 0, 7));
                $update = [$stage.'_by' => auth()->id(), $stage.'_at' => now(), 'updated_at' => now()];
                if ($d['decision'] === 'reject') {
                    // Absensi yang ditolak tidak dihitung hadir.
                    $update += ['verification' => AttendanceVerification::REJECTED, 'status' => 'Alpa', 'review_note' => $d['note'], 'notes' => 'Absensi ditolak: '.$d['note']];
                } else {
                    $update['verification'] = AttendanceVerification::next((int) $row->employee_id, $row->approver_employee_id ? (int) $row->approver_employee_id : null, $stage);
                    if (! empty($d['note'])) {
                        $update['review_note'] = $d['note'];
                    }
                }
                DB::table('attendances')->where('id', $row->id)->update($update);
                Activity::log(($d['decision'] === 'reject' ? 'Menolak' : 'Menyetujui').' absensi '.$row->date, 'Absensi', $row->employee_id);
                if ($d['decision'] === 'reject') {
                    Activity::notify([], 'Absensi '.$row->date.' ditolak: '.$d['note'], '/attendance', $row->employee_id);
                } elseif ($update['verification'] === AttendanceVerification::PAYROLL) {
                    Activity::notify(['hrd_payroll'], 'Verifikasi absensi menunggu', '/attendance');
                } elseif ($update['verification'] === AttendanceVerification::SPV) {
                    Activity::notify(['spv_hrd'], 'Verifikasi absensi menunggu', '/attendance');
                }
                $done++;
            }
        });
        abort_unless($done, 422, 'Tidak ada absensi yang dapat Anda proses pada pilihan tersebut.');

        return back()->with('success', $done.' absensi '.($d['decision'] === 'reject' ? 'ditolak.' : 'disetujui.'));
    }

    public function photo(int $id, string $side)
    {
        abort_unless(in_array($side, ['in', 'out'], true), 404);
        $row = DB::table('attendances')->find($id);
        abort_unless($row && $row->{'photo_'.$side} && Storage::disk('local')->exists($row->{'photo_'.$side}), 404);
        $user = auth()->user();
        abort_unless((int) $row->employee_id === (int) $user->employee_id || (int) $row->approver_employee_id === (int) $user->employee_id
            || in_array($user->role, ['hrd_payroll', 'spv_hrd', 'owner'], true)
            || (in_array($user->role, ['manager', 'leader'], true) && Access::employees()->whereKey($row->employee_id)->exists()), 403);

        return response()->file(Storage::disk('local')->path($row->{'photo_'.$side}), ['Cache-Control' => 'private, max-age=600']);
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
