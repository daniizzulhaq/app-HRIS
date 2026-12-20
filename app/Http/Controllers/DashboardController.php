<?php

namespace App\Http\Controllers;

use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Support\Access;
use App\Support\Approval;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $r)
    {
        $r->validate(['month' => 'nullable|date_format:Y-m']);
        $month = $r->input('month', now()->format('Y-m'));
        $ids = Access::employees()->select('id');
        if (auth()->user()->role === 'hrd_legal') {
            return redirect('/data/compliance');
        }if (auth()->user()->role === 'employee') {
            return redirect('/attendance');
        }
        $employees = Access::employees()->count();
        $active = Access::employees()->where('status', 'Aktif')->count();
        $today = DB::table('attendances')->whereIn('employee_id', $ids)->whereDate('date', today())->get();
        $attendance = DB::table('attendances')->whereIn('employee_id', $ids)->where('date', 'like', $month.'%');
        $pendingQuery = DB::table('leave_requests')->whereIn('leave_requests.employee_id', $ids)->whereIn('leave_requests.status', Approval::PENDING);
        if (auth()->user()->role === 'hrd_payroll') { $pendingQuery->where('leave_requests.employee_id', auth()->user()->employee_id); }
        $pending = (clone $pendingQuery)->count();
        $requests = (clone $pendingQuery)->join('employees', 'employees.id', '=', 'leave_requests.employee_id')->select('leave_requests.*', 'employees.name')->latest('leave_requests.id')->limit(4)->get();
        $departments = DB::table('departments')->join('employees', 'employees.department_id', '=', 'departments.id')->whereIn('employees.id', $ids)->select('departments.name')->selectRaw('COUNT(*) total')->groupBy('departments.id', 'departments.name')->orderByDesc('total')->get();
        $newEmployees = Access::employees()->with(['department', 'position'])->latest('joined_at')->limit(5)->get();
        $contracts = Access::can('contracts') ? DB::table('contracts')->join('employees', 'employees.id', '=', 'contracts.employee_id')->where('contracts.status', 'Aktif')->whereBetween('end_date', [today()->toDateString(), today()->addDays(30)->toDateString()])->select('contracts.*', 'employees.name')->orderBy('end_date')->limit(4)->get() : collect();
        $chart = ['labels' => [], 'present' => [], 'late' => [], 'leave' => []];
        for ($day = Carbon::parse($month.'-01'); $day->format('Y-m') === $month; $day->addDay()) {
            if ($day->isWeekend()) {
                continue;
            }$dayRows = (clone $attendance)->where('date', $day->toDateString())->get();
            $chart['labels'][] = $day->format('d');
            $chart['present'][] = $dayRows->where('status', 'Hadir')->count();
            $chart['late'][] = $dayRows->where('late_minutes', '>', 0)->count();
            $chart['leave'][] = $dayRows->whereIn('status', ['Cuti', 'Izin', 'Sakit'])->count();
        }
        $payroll = Access::can('compensation') ? PayrollItem::whereHas('period', fn ($q) => $q->where('month', $month)->whereIn('status', ['Disetujui', 'Dibayar']))->sum('net') : null;
        $period = Access::can('compensation') ? PayrollPeriod::where('month', $month)->first() : null;

        return view('dashboard', compact('month', 'employees', 'active', 'today', 'pending', 'requests', 'departments', 'newEmployees', 'contracts', 'chart', 'payroll', 'period'));
    }

    public function profile()
    {
        $employee = auth()->user()->employee()->with(['department', 'position', 'manager'])->firstOrFail();

        return view('profile', compact('employee') + ['attendance' => DB::table('attendances')->where('employee_id', $employee->id)->where('date', 'like', now()->format('Y-m').'%')->count(), 'requests' => DB::table('leave_requests')->where('employee_id', $employee->id)->latest()->limit(5)->get(), 'slips' => PayrollItem::with('period')->where('employee_id', $employee->id)->whereHas('period', fn ($q) => $q->whereNotNull('published_at'))->latest()->limit(3)->get()]);
    }

    public function organization()
    {
        return view('organization', ['departments' => DB::table('departments')->get(), 'employees' => Access::employees()->with(['position', 'manager'])->get()]);
    }

    public function notifications()
    {
        return view('notifications', ['rows' => DB::table('notifications')->where('user_id', auth()->id())->latest()->paginate(20)]);
    }

    public function read(int $id)
    {
        $row = DB::table('notifications')->where('user_id', auth()->id())->where('id', $id)->first();
        abort_unless($row, 404);
        DB::table('notifications')->where('id', $id)->update(['read_at' => now()]);

        return redirect($row->url);
    }

    public function audit()
    {
        return view('audit',['rows' => DB::table('audit_logs')->leftJoin('users','users.id','=','audit_logs.user_id')->select('audit_logs.*','users.name')->latest('audit_logs.id')->paginate(25)]);
    }
}
