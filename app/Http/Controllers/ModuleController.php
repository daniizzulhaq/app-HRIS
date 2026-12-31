<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Record;
use App\Models\User;
use App\Services\Activity;
use App\Services\GovernmentReportingSchedule;
use App\Services\PayrollService;
use App\Services\WarningLetterService;
use App\Support\Access;
use App\Support\ApplicantData;
use App\Support\VacancyData;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ModuleController extends Controller
{
    public function module(string $module, bool $write = false): array
    {
        $m = config("modules.$module");
        abort_unless($m, 404);
        abort_unless(Access::can($m['area'], $write), 403);

        return $m;
    }

    private function query(array $m)
    {
        $q = Record::at($m['table'])->newQuery();
        if ($m['table'] === 'employees') {
            $q->whereIn('id', Access::employees()->select('id'));
        } elseif (isset($m['fields']['employee_id'])) {
            $q->whereIn('employee_id', Access::employees()->select('id'));
        }

        return $q;
    }

    public function index(Request $request, string $module)
    {
        $m = $this->module($module);
        if ($module === 'accounts') {
            return redirect()->route('modules.index', 'employees');
        }
        if ($module === 'applicants') {
            $rows = ApplicantData::query($request)->latest('applicants.id')->paginate(10)->withQueryString();
            return view('modules.index', compact('m', 'module', 'rows') + ['lookups' => $this->lookups($m)]);
        }
        $q = $this->query($m);
        if ($request->filled('q')) {
            $term = mb_substr($request->string('q')->toString(), 0, 100);
            $q->where(function ($q) use ($m, $term) {
                foreach ($m['fields'] as $key => $f) {
                    if (in_array($f['type'], ['text', 'email', 'select', 'textarea'])) {
                        $q->orWhere($key, 'like', '%'.$term.'%');
                    }
                }
            });
        }
        if ($request->filled('department') && isset($m['fields']['department_id'])) {
            $q->where('department_id', $request->integer('department'));
        }
        if ($request->filled('status') && isset($m['fields']['status'])) {
            $q->where('status', $request->string('status')->toString());
        }
        $rows = $q->latest('id')->paginate(10)->withQueryString();

        $governmentSchedule = null;
        if ($module === 'compliance') {
            $request->validate(['calendar_year' => 'nullable|integer|between:2000,2100']);
            $year = $request->integer('calendar_year', (int)date('Y'));
            $governmentSchedule = ['year' => $year, 'entries' => app(GovernmentReportingSchedule::class)->entries($year)];
        }
        return view('modules.index', compact('m', 'module', 'rows', 'governmentSchedule') + ['lookups' => $this->lookups($m)]);
    }

    public function create(string $module)
    {
        if ($module === 'accounts') {
            $this->module($module);

            return redirect()->route('modules.create', 'employees');
        }
        $m = $this->module($module, true);

        return view('modules.form', compact('m', 'module') + ['row' => null, 'lookups' => $this->lookups($m), 'recruitmentStructure' => $this->recruitmentStructure($module), 'governmentSchedule' => $this->governmentSchedule($module)]);
    }

    public function edit(string $module, int $id)
    {
        if ($module === 'accounts') {
            return $this->accountRedirect($id, true);
        }
        $m = $this->module($module, true);
        $row = $this->query($m)->findOrFail($id);
        $linkedAccount = $module === 'employees' ? User::where('employee_id', $id)->first() : null;

        return view('modules.form', compact('m', 'module', 'row', 'linkedAccount') + ['lookups' => $this->lookups($m), 'recruitmentStructure' => $this->recruitmentStructure($module), 'governmentSchedule' => $this->governmentSchedule($module, $row)]);
    }

    public function show(string $module, int $id)
    {
        if ($module === 'accounts') {
            return $this->accountRedirect($id);
        }
        $m = $this->module($module);
        $row = $this->query($m)->findOrFail($id);
        $linkedAccount = $module === 'employees' ? User::where('employee_id', $id)->first() : null;

        if ($module === 'employees' && Access::can('employees', true)
            && (int) session('employee_account.employee_id') === $id
            && (int) session('employee_account.created_by') === (int) auth()->id()) {
            $account = session()->pull('employee_account');
            $account['password'] = Crypt::decryptString($account['password']);

            return response()->view('modules.show', compact('m', 'module', 'row', 'account', 'linkedAccount') + ['lookups' => $this->lookups($m)])
                ->header('Cache-Control', 'no-store, private');
        }

        return view('modules.show', compact('m', 'module', 'row', 'linkedAccount') + ['lookups' => $this->lookups($m)]);
    }

    private function accountRedirect(int $id, bool $edit = false)
    {
        $this->module('accounts');
        $user = User::findOrFail($id);

        return $user->employee_id
            ? redirect()->route($edit ? 'modules.edit' : 'modules.show', ['employees', $user->employee_id])
            : redirect()->route('modules.index', 'employees')->with('success', 'Kelola akun login melalui Data karyawan.');
    }

    public function store(Request $request, string $module)
    {
        return $this->save($request, $module);
    }

    public function update(Request $request, string $module, int $id)
    {
        return $this->save($request, $module, $id);
    }

    private function save(Request $request, string $module, ?int $id = null)
    {
        $m = $this->module($module, true);
        $row = $id ? $this->query($m)->findOrFail($id) : Record::at($m['table']);
        if ($module === 'adjustments' && $id) abort_if(DB::table('disciplinary_letters')->where('payroll_adjustment_id', $id)->exists(), 403, 'Potongan SP dikelola melalui surat peringatan oleh Legal.');
        $rules = [];
        foreach ($m['fields'] as $key => $f) {
            $rule = $f['rules'];
            if ($id && $f['type'] === 'file') {
                $rule = str_replace('required', 'nullable', $rule);
            }
            $rules[$key] = explode('|', $rule);
        }
        foreach (match ($m['table']) {
            'employees' => ['employee_number', 'email', 'nik'],'departments' => ['name', 'code'],'users' => ['email', 'employee_id'],'contracts','letters','disciplinary_letters' => ['number'],'compensations' => ['employee_id'],default => []
        } as $unique) {
            $rules[$unique][] = Rule::unique($m['table'], $unique)->ignore($id);
        }
        $linkedAccount = $module === 'employees' && $id ? User::where('employee_id', $id)->first() : null;
        if ($module === 'employees') {
            $rules['email'][] = Rule::unique('users', 'email')->ignore($linkedAccount?->id);
            $rules['account_role'] = ['sometimes', 'required', Rule::in(array_keys(Access::ROLES))];
            $rules['password'] = ['nullable', 'string', 'min:12', 'max:100', 'confirmed'];
            if ($linkedAccount && $linkedAccount->id === auth()->id()) {
                $rules['account_role'] = ['sometimes', 'required', Rule::in([$linkedAccount->role])];
                $rules['password'] = ['prohibited'];
            }
        }
        if (isset($rules['end_date'])) {
            $rules['end_date'][] = 'after_or_equal:start_date';
        }
        if (isset($rules['ended_at'])) {
            $rules['ended_at'][] = 'after_or_equal:joined_at';
        }
        if ($module === 'employees' && in_array($request->input('status'), ['Nonaktif', 'Resign', 'PHK'])) {
            $rules['ended_at'][] = 'required';
        }
        if ($module === 'contracts' && in_array($request->input('status'), ['Resign', 'PHK'])) {
            $rules['end_date'][] = 'required';
        }
        if ($module === 'contracts' && $request->input('type') === 'PKWT') {
            $rules['end_date'][] = 'required';
        }
        if ($module === 'compliance' && $request->input('status') === 'Dilaporkan') {
            $rules['reported_at'][] = 'required';
            $rules['reference'][] = 'required';
            if (! $row->file_path) {
                $rules['file_path'][] = 'required';
            }
        }
        if ($module === 'compliance' && $request->filled('opens_at')) $rules['deadline'][] = 'after_or_equal:opens_at';
        if ($module === 'warnings') {
            $amount = (float)$request->input('deduction_amount', 0);
            if ($amount > 0) $rules['payroll_month'][] = 'required';
            if (str_starts_with((string)$request->input('type'), 'Surat teguran')) $rules['deduction_amount'][] = 'max:0';
            if ($row->status === 'Diterbitkan' && $request->input('status') === 'Draft') {
                $request->validate(['status' => 'not_in:Draft'], ['status.not_in' => 'Surat yang sudah diterbitkan tidak dapat dikembalikan menjadi draft. Gunakan status Dibatalkan.']);
            }
        }
        $data = $request->validate($rules);
        $loginData = [];
        if ($module === 'employees') {
            $loginData = ['role' => $data['account_role'] ?? $linkedAccount?->role ?? 'employee', 'password' => $data['password'] ?? null];
            unset($data['account_role'], $data['password']);
        }
        if ($module === 'warnings') {
            $data['deduction_amount'] = $data['deduction_amount'] ?? 0;
            if ((float)$data['deduction_amount'] === 0) $data['payroll_month'] = null;
        }
        if ($module === 'compliance') {
            $request->validate([
                'use_schedule' => 'nullable|boolean',
                'schedule_year' => 'nullable|required_if:use_schedule,1|integer|between:2000,2100',
                'schedule_slot' => 'nullable|required_if:use_schedule,1|string|max:10',
            ]);
            if ($request->boolean('use_schedule')) {
                $entry = app(GovernmentReportingSchedule::class)->find($data['type'], $request->integer('schedule_year'), $request->string('schedule_slot')->toString());
                $data['period'] = $entry['period'];
                $data['reporting_year'] = $entry['reporting_year'];
                $data['reporting_slot'] = $entry['reporting_slot'];
                $data['schedule_key'] = $entry['schedule_key'];
                validator($data, ['schedule_key' => [Rule::unique('compliance_reports', 'schedule_key')->ignore($id)]], ['schedule_key.unique' => 'Agenda untuk jenis laporan dan periode ini sudah ada. Silakan perbarui agenda tersebut.'])->validate();
            } elseif ($request->has('use_schedule') || $row->type !== $data['type'] || $row->period !== $data['period']) {
                $data['reporting_year'] = $data['reporting_slot'] = $data['schedule_key'] = null;
            }
        }
        if ($module === 'applicants') {
            $data = ApplicantData::prepare($data);
            if ($row->import_key) $data['import_key'] = ApplicantData::fingerprint(array_replace($row->getAttributes(), $data));
        }
        if ($module === 'vacancies' && !empty($data['position_id'])) {
            $request->validate(['position_id' => [Rule::exists('positions', 'id')->where('department_id', $data['department_id'])]]);
        }
        if ($module === 'vacancies' && $row->import_key) $data['import_key'] = VacancyData::fingerprint(array_replace($row->getAttributes(),$data));
        if (isset($data['employee_id'])) {
            Access::assertEmployee((int) $data['employee_id']);
        }
        if ($module === 'employees') {
            if (!empty($data['birth_date'])) {
                abort_if($data['birth_date'] > today()->toDateString(), 422, 'Tanggal lahir tidak boleh di masa depan.');
            }
            abort_unless(DB::table('positions')->where('id', $data['position_id'])->where('department_id', $data['department_id'])->exists(), 422, 'Jabatan harus berada dalam departemen yang dipilih.');
            if (! empty($data['manager_id'])) {
                $manager = (int) $data['manager_id'];
                $visited = [];
                while ($manager) {
                    abort_if($manager === $id || in_array($manager, $visited), 422, 'Struktur atasan tidak boleh membentuk siklus.');
                    $visited[] = $manager;
                    $manager = (int) DB::table('employees')->where('id', $manager)->value('manager_id');
                }
            }
        }
        if ($module === 'policies') {
            app(PayrollService::class)->validatePolicy($data, $id);
        }
        if ($module === 'indicators') {
            abort_if($data['direction'] === 'higher' && (float) $data['target'] <= 0, 422, 'Target indikator semakin tinggi harus lebih dari nol.');
        }
        if ($module === 'legal') {
            abort_if(!empty($data['issued_at']) && !empty($data['expires_at']) && $data['expires_at'] < $data['issued_at'], 422, 'Masa berlaku harus setelah tanggal terbit.');
            if ($data['status'] === 'Selesai' && !$row->file_path && !$request->hasFile('file_path')) {
                $request->validate(['file_path' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120']);
            }
        }
        $newFiles = [];
        $oldFiles = [];
        $account = null;
        try {
            DB::transaction(function () use ($m, $module, $request, $id, $row, $data, $loginData, &$newFiles, &$oldFiles, &$account) {
                if ($module === 'adjustments') {
                    foreach (array_unique(array_filter([$row->month, $data['month']])) as $month) {
                        app(PayrollService::class)->mutableMonth($month, false);
                    }
                    if ($data['type'] === 'THR') {
                        abort_unless((float) $data['amount'] > 0 && (float) $data['amount'] <= 5, 422, 'THR menggunakan multiplier di atas 0 sampai 5.');
                        abort_if(DB::table('payroll_adjustments')->where('employee_id', $data['employee_id'])->where('type', 'THR')->where('month', 'like', substr($data['month'], 0, 4).'%')->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 422, 'THR karyawan sudah dicatat pada tahun ini.');
                    }
                }
                if ($module === 'compensations') {
                    foreach (\App\Models\PayrollPeriod::where('status', 'Draft')->whereNotNull('generated_at')->orderBy('month')->get() as $draft) {
                        app(PayrollService::class)->mutableMonth($draft->month, false);
                    }
                }
                if ($module === 'settings') {
                    abort_if(! $id && DB::table('company_settings')->exists(), 422, 'Edit identitas perusahaan yang sudah ada.');
                }
                foreach ($m['fields'] as $key => $f) {
                    if ($f['type'] === 'file') {
                        unset($data[$key]);
                        if ($request->hasFile($key)) {
                            $path = $request->file($key)->store('documents/'.now()->format('Y/m'), 'local');
                            abort_unless($path, 500, 'Dokumen gagal disimpan.');
                            $newFiles[] = $path;
                            if ($row->$key) {
                                $oldFiles[] = $row->$key;
                            }$data[$key] = $path;
                        }
                    }
                }
                $row->fill($data)->save();
                if ($module === 'employees') {
                    $user = User::where('employee_id', $row->id)->lockForUpdate()->first();
                    $created = ! $user;
                    $password = $loginData['password'] ?: ($created ? 'password' : null);
                    $user ??= new User(['employee_id' => $row->id]);
                    $user->fill(['name' => $row->name, 'email' => $row->email, 'role' => $loginData['role']]);
                    if ($password !== null) {
                        $user->password = $password;
                    }
                    if ($user->isDirty()) {
                        $user->save();
                        Activity::log($created ? 'Membuat akun otomatis' : 'Memperbarui akun dari data karyawan', 'Akun', $user->id);
                    }
                    if ($password !== null) {
                        $account = ['employee_id' => $row->id, 'created_by' => auth()->id(), 'email' => $user->email,
                            'role' => $user->role, 'created' => $created, 'password' => Crypt::encryptString($password)];
                    }
                }
                if ($module === 'warnings') app(WarningLetterService::class)->sync($row);
                if ($module === 'employees' && !empty($row->manager_id)) {
                    DB::table('leave_requests')->where('employee_id', $row->id)->where('status', 'Menunggu atasan')->whereNull('approver_employee_id')->update(['approver_employee_id' => $row->manager_id, 'updated_at' => now()]);
                }
                if ($module === 'contracts' && in_array($row->status, ['Resign', 'PHK'])) {
                    Employee::whereKey($row->employee_id)->update(['status' => $row->status, 'ended_at' => $row->end_date]);
                }
                Activity::log($id ? 'Memperbarui' : 'Menambahkan', $m['title'], $row->id);
                if ($module === 'contracts' && $row->end_date && $row->end_date <= now()->addDays(30)->toDateString()) {
                    Activity::notify(['hrd_payroll'], 'Kontrak '.$row->number.' segera berakhir', '/data/contracts/'.$row->id);
                }
            });
        } catch (\Throwable $e) {
            foreach ($newFiles as $path) {
                Storage::disk('local')->delete($path);
            }throw $e;
        }
        foreach ($oldFiles as $path) {
            Storage::disk('local')->delete($path);
        }

        $response = redirect()->route('modules.show', [$module, $row->id])->with('success', $module === 'employees' ? 'Data karyawan dan akun login berhasil disimpan.' : 'Data berhasil disimpan.');
        if ($account) {
            $response->with('employee_account', $account);
        }

        return $response;
    }

    public function destroy(string $module, int $id)
    {
        $m = $this->module($module, true);
        abort_if(in_array($module, ['employees', 'accounts', 'settings', 'contracts', 'careers', 'policies', 'warnings']), 403, 'Data historis harus dipertahankan. Gunakan pembaruan status.');
        $row = $this->query($m)->findOrFail($id);
        DB::transaction(function () use ($module, $m, $row) {
            if ($module === 'adjustments') {
                abort_if(DB::table('disciplinary_letters')->where('payroll_adjustment_id', $row->id)->exists(), 403, 'Potongan SP dikelola melalui surat peringatan oleh Legal.');
                app(PayrollService::class)->mutableMonth($row->month, false);
            }$row->delete();
            Activity::log('Menghapus', $m['title'], $row->id);
        });
        if ($row->file_path) {
            Storage::disk('local')->delete($row->file_path);
        }

        return redirect()->route('modules.index', $module)->with('success', 'Data dihapus.');
    }

    public function file(string $module, int $id)
    {
        $m = $this->module($module);
        $row = $this->query($m)->findOrFail($id);
        abort_unless($row->file_path && Storage::disk('local')->exists($row->file_path), 404);
        Activity::log('Mengunduh dokumen', $m['title'], $id);

        return Storage::disk('local')->download($row->file_path);
    }

    public function letter(int $id)
    {
        $m = $this->module('letters');
        $row = $this->query($m)->findOrFail($id);
        $employee = Employee::with(['department', 'position'])->findOrFail($row->employee_id);
        $body = strtr($row->body, ['{nama}' => $employee->name, '{nik}' => $employee->employee_number, '{jabatan}' => $employee->position->name, '{departemen}' => $employee->department->name, '{tanggal_masuk}' => $employee->joined_at->translatedFormat('d F Y')]);
        Activity::log('Mencetak surat', 'letters', $id);

        return Pdf::loadView('pdf.letter', compact('row', 'employee', 'body') + ['company' => DB::table('company_settings')->first()])->download('surat-'.$id.'.pdf');
    }

    public function warning(int $id)
    {
        $m = $this->module('warnings');
        $row = $this->query($m)->findOrFail($id);
        $employee = Employee::with(['department', 'position'])->findOrFail($row->employee_id);
        $body = strtr($row->body, ['{nama}' => $employee->name, '{nik}' => $employee->employee_number, '{jabatan}' => $employee->position->name, '{departemen}' => $employee->department->name]);
        Activity::log('Mencetak surat teguran / SP', 'warnings', $id);
        return Pdf::loadView('pdf.warning', compact('row', 'employee', 'body') + ['company' => DB::table('company_settings')->first()])->download('surat-teguran-sp-'.$id.'.pdf');
    }

    private function governmentSchedule(string $module, ?Record $row = null): ?array
    {
        if ($module !== 'compliance') return null;
        $year = (int)($row?->reporting_year ?? date('Y'));
        return ['year' => $year, 'entries' => app(GovernmentReportingSchedule::class)->entries($year)];
    }

    private function recruitmentStructure(string $module): ?array
    {
        return $module === 'vacancies' ? [
            'departments' => DB::table('departments')->orderBy('name')->get(['id', 'name', 'code', 'description']),
            'positions' => DB::table('positions')->orderBy('name')->get(['id', 'name', 'department_id', 'level']),
        ] : null;
    }

    public function lookups(array $m): array
    {
        $lookups = [];
        foreach ($m['fields'] as $key => $f) {
            if ($f['type'] === 'relation') {
                $table = $f['options']['table'];
                $q = DB::table($table);
                if ($table === 'employees') {
                    $q->whereIn('id',Access::employees()->select('id'));
                }
                $lookups[$key] = $q->orderBy($f['options']['label'])->pluck($f['options']['label'],'id')->all();
            }
        }

        return $lookups;
    }
}
