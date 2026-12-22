<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\Activity;
use App\Services\PayrollService;
use App\Support\Approval;
use App\Support\LeaveEntitlement;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RequestController extends Controller
{
    private function scope()
    {
        return DB::table('leave_requests')->where(function ($q) {
            $u = auth()->user();
            if (in_array($u->role, ['spv_hrd', 'owner'])) {
                $q->whereRaw('1 = 1');
            } elseif ($u->role === 'hrd_payroll') {
                $q->whereIn('leave_requests.status', [...Approval::FINAL, 'Menunggu verifikasi personalia'])->orWhere('leave_requests.personnel_by', $u->id)->orWhere('leave_requests.employee_id', $u->employee_id);
            } elseif (in_array($u->role, ['leader', 'manager'])) {
                $q->where('leave_requests.approver_employee_id', $u->employee_id)->orWhere('leave_requests.management_employee_id', $u->employee_id)->orWhere('leave_requests.employee_id', $u->employee_id);
            } else {
                $q->where('leave_requests.employee_id', $u->employee_id);
            }
        });
    }

    /** Tahap yang dapat diputuskan pengguna saat ini untuk sebuah pengajuan, atau null. */
    private function stage(object $row): ?string
    {
        $u = auth()->user();
        if ((int) $row->employee_id === (int) $u->employee_id) {
            return null;
        }

        return match (true) {
            $row->status === 'Menunggu atasan' && in_array($u->role, Approval::APPROVER_ROLES, true) && (int) $row->approver_employee_id === (int) $u->employee_id => 'atasan',
            $row->status === 'Menunggu verifikasi personalia' && $u->role === 'hrd_payroll' && (int) $row->leader_by !== (int) $u->id => 'personalia',
            $row->status === 'Menunggu verifikasi HRD' && $u->role === 'spv_hrd' && $row->leader_by && (int) $row->leader_by !== (int) $u->id => 'hrd',
            $row->status === 'Menunggu persetujuan manajemen' && $u->role === 'owner' && (int) $row->leader_by !== (int) $u->id => 'manajemen',
            default => null,
        };
    }

    /** Urutan tahap setelah atasan: SPV HRD → Direktur → HRD Payroll (verifikasi akhir). */
    private const AFTER_SUPERIOR = ['hrd' => 'Menunggu verifikasi HRD', 'manajemen' => 'Menunggu persetujuan manajemen', 'personalia' => 'Menunggu verifikasi personalia'];

    /** Apakah tahap tersebut dijalankan untuk pengajuan ini (orang yang sama tidak menyetujui dua kali). */
    private function stepNeeded(object $row, string $step): bool
    {
        return match ($step) {
            'hrd' => Approval::hrdAvailable((int) $row->employee_id, (int) $row->approver_employee_id),
            'manajemen' => (bool) $row->management_employee_id,
            'personalia' => Approval::personnelAvailable((int) $row->employee_id, (int) $row->approver_employee_id),
        };
    }

    /** Status berikutnya setelah tahap $after selesai disetujui. */
    private function nextStatus(object $row, string $after): string
    {
        $steps = array_keys(self::AFTER_SUPERIOR);
        $from = $after === 'atasan' ? 0 : array_search($after, $steps, true) + 1;
        foreach (array_slice($steps, $from) as $step) {
            if ($this->stepNeeded($row, $step)) {
                return self::AFTER_SUPERIOR[$step];
            }
        }

        return 'Terverifikasi';
    }

    /**
     * Kategori cuti dipilih SPV HRD (atau SPV HRD yang menjadi atasan) dan dapat disesuaikan HRD Payroll pada verifikasi
     * akhir. Bila tidak ada tahap HRD sama sekali, Direktur yang memilihnya.
     */
    private function needsCategory(object $row, ?string $stage): bool
    {
        if (! $stage || $row->type === 'Lembur') {
            return false;
        }

        return in_array($stage, ['personalia', 'hrd'], true)
            || ($stage === 'atasan' && auth()->user()->role === 'spv_hrd')
            || ($stage === 'manajemen' && empty($row->category) && ! $this->stepNeeded($row, 'personalia'));
    }

    /** Ringkasan hak cuti tahunan seorang karyawan pada satu tahun. */
    public function balance(Employee $employee, int $year): array
    {
        $entitlement = LeaveEntitlement::forYear($employee, $year);
        $requests = DB::table('leave_requests')->where('employee_id', $employee->id)->whereIn('status', Approval::ACTIVE)->where('start_date', '<=', $year.'-12-31')->where('end_date', '>=', $year.'-01-01')->get()
            ->map(fn ($r) => (array) $r)->filter(fn ($r) => $this->consumesQuota($r));
        $used = $requests->filter(fn ($r) => in_array($r['status'], Approval::FINAL, true))->sum(fn ($r) => $this->workingDays($r, $year));
        $pending = $requests->reject(fn ($r) => in_array($r['status'], Approval::FINAL, true))->sum(fn ($r) => $this->workingDays($r, $year));

        return $entitlement + ['year' => $year, 'used' => $used, 'pending' => $pending, 'left' => $entitlement['days'] - $used - $pending, 'next' => LeaveEntitlement::forYear($employee, $year + 1)];
    }

    public function index(Request $r)
    {
        $q = $this->scope()->join('employees', 'employees.id', '=', 'leave_requests.employee_id');
        if ($r->filled('status')) {
            $q->where('leave_requests.status', $r->string('status')->toString());
        }
        $rows = $q->select('leave_requests.*', 'employees.name', 'employees.employee_number', 'employees.leave_quota')->orderByDesc('leave_requests.id')->paginate(12)->withQueryString();
        $rows->getCollection()->transform(function ($row) {
            $row->stage = $this->stage($row);
            $row->needs_category = $this->needsCategory($row, $row->stage);
            if ($row->needs_category) {
                $year = (int) substr($row->start_date, 0, 4);
                $employee = Employee::find($row->employee_id);
                $row->quota_total = LeaveEntitlement::forYear($employee, $year)['days'];
                $row->quota_from = LeaveEntitlement::usableFrom($employee, $year);
                $row->quota_left = $row->quota_total - $this->quotaUsed($row->employee_id, $year, $row->id);
                $row->request_days = $this->workingDays((array) $row, $year);
            }

            return $row;
        });

        $own = auth()->user()->employee_id ? Employee::find(auth()->user()->employee_id) : null;
        $balance = $own ? $this->balance($own, (int) now()->year) : null;
        $approver = $own ? Approval::approverFor($own) : null;

        return view('requests', ['rows' => $rows, 'balance' => $balance, 'approverName' => $approver ? DB::table('employees')->where('id', $approver)->value('name') : null, 'reviewers' => DB::table('users')->pluck('name', 'id'), 'leaders' => DB::table('employees')->pluck('name', 'id')]);
    }

    public function store(Request $r, PayrollService $service)
    {
        $d = $r->validate(['type' => 'required|in:Cuti,Izin,Sakit,Lembur', 'start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date', 'hours' => 'nullable|numeric|min:0|max:16', 'reason' => 'required|string|max:2000', 'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120']);
        abort_if(auth()->user()->role === 'employee' && $d['type'] !== 'Cuti', 403, 'Akun karyawan menggunakan fitur pengajuan cuti.');
        $r->validate(['end_date' => 'before_or_equal:'.Carbon::parse($d['start_date'])->addDays(60)->toDateString()]);
        $e = Employee::findOrFail(auth()->user()->employee_id);
        abort_unless($e->status === 'Aktif', 422, 'Hanya karyawan aktif yang dapat mengajukan.');
        $approver = Approval::approverFor($e);
        abort_unless($approver, 422, 'Penyetuju sesuai jenjang jabatan (Leader / SPV HRD / Manager / Direktur) dengan akun aktif belum ada. Hubungi HRD untuk melengkapi data atasan.');
        abort_if($d['start_date'] < $e->joined_at->toDateString() || ($e->ended_at && $d['end_date'] > $e->ended_at->toDateString()), 422, 'Pengajuan berada di luar masa kerja.');
        if ($d['type'] === 'Lembur') {
            $r->validate(['hours' => 'required|numeric|gt:0|max:16', 'end_date' => 'same:start_date']);
        } else {
            $d['hours'] = 0;
        }
        $path = null;
        $overQuota = false;
        try {
            DB::transaction(function () use ($r, $d, $e, $approver, $service, &$path, &$overQuota) {
                Employee::whereKey($e->id)->lockForUpdate()->first();
                $this->lockMonths($d, $service);
                $this->checkOverlap($d, $e->id);
                if ($d['type'] === 'Cuti') {
                    // Kuota tidak memblokir pengajuan: HRD menentukan kategori (mis. Potong Gaji) saat verifikasi.
                    $overQuota = ! $this->quotaFits($d + ['category' => null], $e);
                }
                if ($r->hasFile('attachment')) {
                    $path = $r->file('attachment')->store('requests', 'local');
                }
                $id = DB::table('leave_requests')->insertGetId(array_diff_key($d, ['attachment' => 1]) + ['employee_id' => $e->id, 'approver_employee_id' => $approver, 'management_employee_id' => Approval::management($e->id, $approver), 'status' => 'Menunggu atasan', 'attachment' => $path, 'created_at' => now(), 'updated_at' => now()]);
                Activity::log('Mengajukan '.$d['type'], 'Pengajuan', $id);
                Activity::notify([], 'Pengajuan '.$d['type'].' dari '.$e->name, '/requests', $approver);
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }throw $e;
        }

        return back()->with('success', $overQuota ? 'Pengajuan dikirim. Catatan: jumlah hari melebihi sisa hak cuti tahunan (atau hak cuti belum berlaku), HRD dapat mengkategorikannya sebagai potong gaji.' : 'Pengajuan berhasil dikirim.');
    }

    private function lockMonths(array $d, PayrollService $service)
    {
        for ($m = Carbon::parse($d['start_date'])->startOfMonth(); $m->lte(Carbon::parse($d['end_date'])->startOfMonth()); $m->addMonth()) {
            $service->mutableMonth($m->format('Y-m'));
        }
    }

    private function checkOverlap(array $d, int $employee, ?int $except = null)
    {
        $q = DB::table('leave_requests')->where('employee_id', $employee)->whereIn('status', Approval::ACTIVE)->where('start_date', '<=', $d['end_date'])->where('end_date', '>=', $d['start_date'])->when($except, fn ($q) => $q->where('id', '!=', $except));
        if ($d['type'] === 'Lembur') {
            $q->where('type', 'Lembur');
        } else {
            $q->where('type', '!=', 'Lembur');
        }
        if ($q->exists()) {
            throw ValidationException::withMessages(['start_date' => 'Ada pengajuan aktif yang bertumpang tindih pada tanggal ini.']);
        }
    }

    /** Cuti tahunan memotong kuota; pengajuan Cuti yang belum dikategorikan HRD dihitung sementara. */
    private function consumesQuota(array $r): bool
    {
        return ($r['category'] ?? null) === 'Cuti Tahunan' || (empty($r['category']) && $r['type'] === 'Cuti');
    }

    private function workingDays(array $r, int $year): int
    {
        $total = 0;
        for ($day = Carbon::parse(max($r['start_date'], $year.'-01-01')); $day->lte(Carbon::parse(min($r['end_date'], $year.'-12-31'))); $day->addDay()) {
            if (app(PayrollService::class)->workingDay($day, app(PayrollService::class)->policy($day->format('Y-m')))) {
                $total++;
            }
        }

        return $total;
    }

    private function quotaUsed(int $employee, int $year, ?int $except = null): int
    {
        return DB::table('leave_requests')->where('employee_id', $employee)->whereIn('status', Approval::ACTIVE)->where('start_date', '<=', $year.'-12-31')->where('end_date', '>=', $year.'-01-01')->when($except, fn ($q) => $q->where('id', '!=', $except))->get()
            ->map(fn ($r) => (array) $r)->filter(fn ($r) => $this->consumesQuota($r))->sum(fn ($r) => $this->workingDays($r, $year));
    }

    private function quotaFits(array $d, Employee $employee, ?int $except = null): bool
    {
        foreach (range((int) substr($d['start_date'], 0, 4), (int) substr($d['end_date'], 0, 4)) as $year) {
            $entitlement = LeaveEntitlement::forYear($employee, $year);
            $days = $this->workingDays($d, $year);
            // Hari cuti sebelum hak cuti berlaku tidak dapat memakai cuti tahunan.
            if ($days && (! $entitlement['from'] || $d['start_date'] < $entitlement['from']->toDateString())) {
                return false;
            }
            if ($this->quotaUsed($employee->id, $year, $except) + $days > $entitlement['days']) {
                return false;
            }
        }

        return true;
    }

    private function checkQuota(array $d, Employee $employee, ?int $except = null)
    {
        if ($this->consumesQuota($d) && ! $this->quotaFits($d, $employee, $except)) {
            throw ValidationException::withMessages(['category' => 'Sisa hak cuti tahunan tidak mencukupi atau hak cuti belum berlaku pada tanggal tersebut. Pilih kategori Potong Gaji atau tolak pengajuan.']);
        }
    }

    public function review(Request $r, int $id, PayrollService $service)
    {
        abort_unless(in_array(auth()->user()->role, [...Approval::APPROVER_ROLES, 'hrd_payroll']), 403);
        $d = $r->validate(['status' => 'required|in:Disetujui,Ditolak', 'review_note' => 'required|string|max:2000', 'category' => ['nullable', Rule::in(array_keys(Approval::CATEGORIES))]]);
        DB::transaction(function () use ($id, $d, $service) {
            $row = $this->scope()->where('leave_requests.id', $id)->first();
            abort_unless($row, 404);
            abort_if($row->employee_id === auth()->user()->employee_id, 403, 'Pengajuan sendiri harus disetujui pengguna lain.');
            Employee::whereKey($row->employee_id)->lockForUpdate()->first();
            $row = DB::table('leave_requests')->where('id', $id)->lockForUpdate()->first();
            $stage = $this->stage($row);
            abort_unless($stage, 422, 'Tahap atau penanggung jawab pengajuan tidak sesuai.');
            $this->lockMonths((array) $row, $service);
            $approve = $d['status'] === 'Disetujui';
            $employee = Employee::findOrFail($row->employee_id);

            $category = null;
            if ($this->needsCategory($row, $stage) && $approve) {
                $category = $d['category'] ?? null;
                if (! $category) {
                    throw ValidationException::withMessages(['category' => 'Pilih kategori hasil review cuti.']);
                }
                $row->category = $category;
                $this->checkQuota((array) $row, $employee, $id);
            }
            $categoryUpdate = $approve && $category ? ['category' => $category] : [];

            if ($stage === 'atasan') {
                $update = ['leader_by' => auth()->id(), 'leader_at' => now(), 'leader_note' => $d['review_note']];
                if (auth()->user()->role === 'spv_hrd' && $approve) {
                    // SPV HRD sebagai atasan sekaligus menjadi verifikasi SPV HRD.
                    $update += ['reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $d['review_note']] + $categoryUpdate;
                    $status = $this->nextStatus($row, 'hrd');
                } else {
                    $status = $approve ? $this->nextStatus($row, 'atasan') : 'Ditolak';
                }
            } elseif ($stage === 'hrd') {
                $update = ['reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $d['review_note']] + $categoryUpdate;
                $status = $approve ? $this->nextStatus($row, 'hrd') : 'Ditolak';
            } elseif ($stage === 'manajemen') {
                $update = ['management_by' => auth()->id(), 'management_at' => now(), 'management_note' => $d['review_note']] + $categoryUpdate;
                if ($approve && ! $category) {
                    $this->checkQuota((array) $row, $employee, $id);
                }
                $status = $approve ? $this->nextStatus($row, 'manajemen') : 'Ditolak';
            } else {
                $update = ['personnel_by' => auth()->id(), 'personnel_at' => now(), 'personnel_note' => $d['review_note']] + $categoryUpdate;
                $status = $approve ? 'Terverifikasi' : 'Ditolak';
            }

            DB::table('leave_requests')->where('id', $id)->update($update + ['status' => $status, 'updated_at' => now()]);
            if ($status === 'Terverifikasi' && $row->type !== 'Lembur') {
                $this->record($row, $service);
            }
            Activity::log($status, 'Pengajuan', $id);
            Activity::notify([], 'Pengajuan '.$row->type.': '.$status, '/requests', $row->employee_id);
            if ($status === 'Menunggu verifikasi personalia') {
                Activity::notify(['hrd_payroll'], 'Pemeriksaan personalia '.$row->type.' #'.$id, '/requests');
            } elseif ($status === 'Menunggu verifikasi HRD') {
                Activity::notify(['spv_hrd'], 'Verifikasi '.$row->type.' #'.$id, '/requests');
            } elseif ($status === 'Menunggu persetujuan manajemen') {
                Activity::notify(['owner'], 'Persetujuan manajemen '.$row->type.' #'.$id, '/requests');
            } elseif ($status === 'Terverifikasi') {
                Activity::notify(['hrd_payroll'], 'Data '.$row->type.' terverifikasi #'.$id, '/requests');
            }
        });

        return back()->with('success', 'Keputusan pengajuan berhasil disimpan.');
    }

    /** Mencatat hari pengajuan final ke absensi sesuai kategori HRD. */
    private function record(object $row, PayrollService $service): void
    {
        $status = Approval::CATEGORIES[$row->category ?? ''] ?? $row->type;
        $note = 'Pengajuan terverifikasi #'.$row->id.($row->category ? ' · '.$row->category : '');
        for ($day = Carbon::parse($row->start_date); $day->lte(Carbon::parse($row->end_date)); $day->addDay()) {
            if (! $service->workingDay($day, $service->policy($day->format('Y-m')))) {
                continue;
            }
            $a = DB::table('attendances')->where('employee_id', $row->employee_id)->where('date', $day->toDateString())->first();
            abort_if($a && $a->status === 'Hadir', 422, 'Terdapat absensi hadir pada tanggal pengajuan. Koreksi absensi sebelum menyetujui.');
            DB::table('attendances')->updateOrInsert(['employee_id' => $row->employee_id, 'date' => $day->toDateString()], ['status' => $status, 'clock_in' => null, 'clock_out' => null, 'late_minutes' => 0, 'notes' => $note, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function cancel(int $id, PayrollService $service)
    {
        DB::transaction(function () use ($id, $service) {
            $row = DB::table('leave_requests')->where('id', $id)->where('employee_id', auth()->user()->employee_id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless(in_array($row->status, Approval::CANCELLABLE, true), 422);
            $this->lockMonths((array) $row, $service);
            DB::table('leave_requests')->where('id', $id)->update(['status' => 'Dibatalkan', 'updated_at' => now()]);
            Activity::log('Membatalkan', 'Pengajuan', $id);
        });

        return back()->with('success','Pengajuan dibatalkan.');
    }

    public function file(int $id)
    {
        $row = $this->scope()->where('leave_requests.id',$id)->first();
        abort_unless($row && $row->attachment && Storage::disk('local')->exists($row->attachment),404);
        Activity::log('Mengunduh lampiran','Pengajuan',$id);

        return Storage::disk('local')->download($row->attachment);
    }
}
