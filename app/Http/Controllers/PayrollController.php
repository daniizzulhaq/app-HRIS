<?php

namespace App\Http\Controllers;

use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Services\Activity;
use App\Services\PayrollService;
use App\Support\Access;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayrollController extends Controller
{
    public function index()
    {
        $periods = PayrollPeriod::withCount('items')->withSum('items', 'net')->orderByDesc('month')->paginate(12);
        if (auth()->user()->role === 'employee') {
            return view('payroll.slips', ['items' => PayrollItem::with('period')->where('employee_id', auth()->user()->employee_id)->whereHas('period', fn ($q) => $q->whereNotNull('published_at'))->latest('id')->paginate(12)]);
        }

        return view('payroll.index', compact('periods'));
    }

    public function store(Request $r)
    {
        $d = $r->validate(['month' => 'required|date_format:Y-m']);
        PayrollPeriod::firstOrCreate($d);

        return back()->with('success', 'Periode tersedia. HRD dapat memvalidasi rekap.');
    }

    public function show(PayrollPeriod $period, PayrollService $service)
    {
        abort_if(auth()->user()->role === 'employee', 403);

        return view('payroll.show', compact('period') + ['items' => $period->items()->with('employee')->get(), 'recap' => $service->recap($period->month)]);
    }

    public function action(Request $r, PayrollPeriod $period, PayrollService $service)
    {
        $d = $r->validate(['action' => 'required|in:validate,reopen,generate,review,approve,reject,pay,publish', 'payment_reference' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:2000']);
        $allowed = match ($d['action']) {
            'validate','reopen','review' => ['spv_hrd'], 'approve','reject' => ['owner'], default => ['hrd_payroll']
        };
        abort_unless(in_array(auth()->user()->role, $allowed), 403);
        if ($d['action'] === 'pay') {
            $r->validate(['payment_reference' => 'required|string|max:255']);
        }
        if ($d['action'] === 'reject') {
            $r->validate(['notes' => 'required|string|max:2000']);
        }
        DB::transaction(function () use ($period, $d, $service) {
            $p = PayrollPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            switch ($d['action']) {
                case 'validate':abort_unless($p->status === 'Draft', 422);
                    $service->validateAttendance($p);
                    break;
                case 'reopen':abort_unless($p->status === 'Draft', 422, 'Payroll sudah direview.');
                    $p->items()->delete();
                    $p->update(['attendance_validated_at' => null, 'validated_by' => null, 'generated_at' => null, 'policy_snapshot' => null]);
                    Activity::log('Membuka validasi absensi', 'payroll', $p->id);
                    break;
                case 'generate':$service->generate($p);
                    break;
                case 'review':abort_unless($p->status === 'Draft' && $p->generated_at && $p->items()->exists(), 422, 'Hitung payroll terlebih dahulu.');
                    $p->update(['status' => 'Menunggu persetujuan', 'reviewed_at' => now(), 'reviewed_by' => auth()->id(), 'notes' => null]);
                    Activity::notify(['owner'], 'Payroll '.$p->month.' menunggu persetujuan', '/payroll/'.$p->id);
                    break;
                case 'approve':abort_unless($p->status === 'Menunggu persetujuan' && $p->reviewed_by !== auth()->id(), 422);
                    $p->update(['status' => 'Disetujui', 'approved_at' => now(), 'approved_by' => auth()->id()]);
                    Activity::notify(['hrd_payroll'], 'Payroll '.$p->month.' disetujui dan dikunci', '/payroll/'.$p->id);
                    break;
                case 'reject':abort_unless($p->status === 'Menunggu persetujuan', 422);
                    $p->update(['status' => 'Draft', 'reviewed_at' => null, 'reviewed_by' => null, 'notes' => $d['notes']]);
                    Activity::notify(['hrd_payroll', 'spv_hrd'], 'Payroll '.$p->month.' perlu revisi', '/payroll/'.$p->id);
                    break;
                case 'pay':abort_unless($p->status === 'Disetujui' && ! $p->paid_at, 422);
                    $p->update(['status' => 'Dibayar', 'paid_at' => now(), 'payment_reference' => $d['payment_reference']]);
                    break;
                case 'publish':abort_unless($p->status === 'Dibayar' && ! $p->published_at, 422);
                    $p->update(['published_at' => now()]);
                    foreach ($p->items as $item) {
                        Activity::log('Slip siap didistribusikan oleh Payroll', 'payroll_items', $item->id);
                    }break;
            }
            Activity::log('Payroll: '.$d['action'], 'payroll', $p->id);
        });

        return back()->with('success', 'Tahapan payroll berhasil diproses.');
    }

    public function slip(PayrollItem $item)
    {
        if (auth()->user()->role === 'employee') {
            abort_unless($item->employee_id === auth()->user()->employee_id && $item->period->published_at, 403);
        } else {
            abort_unless(Access::can('compensation') && $item->period->published_at, 403, 'Slip diterbitkan setelah pembayaran.');
        }
        Activity::log('Mengunduh slip', 'payroll_items', $item->id);

        return Pdf::loadView('pdf.slip', compact('item') + ['company' => DB::table('company_settings')->first()])->download('slip-'.$item->period->month.'-'.$item->breakdown['number'].'.pdf');
    }
}
