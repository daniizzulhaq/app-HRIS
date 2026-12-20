<?php

namespace App\Http\Controllers;

use App\Services\GovernmentReportingSchedule;
use App\Support\Access;
use Illuminate\Http\Request;

class GovernmentReportingController extends Controller
{
    public function schedule(Request $request, GovernmentReportingSchedule $schedule)
    {
        abort_unless(Access::can('compliance'), 403);
        $data = $request->validate(['year' => 'required|integer|between:2000,2100']);
        return response()->json(['entries' => $schedule->entries((int)$data['year'])]);
    }

    public function generate(Request $request, GovernmentReportingSchedule $schedule)
    {
        abort_unless(Access::can('compliance', true), 403);
        $data = $request->validate(['year' => 'required|integer|between:2000,2100']);
        $counts = $schedule->generate((int)$data['year']);
        return redirect()->route('modules.index', ['module' => 'compliance', 'calendar_year' => $data['year']])
            ->with('success', 'Agenda '.$data['year'].': '.$counts['added'].' pelaporan ditambahkan, '.$counts['skipped'].' sudah ada.');
    }
}
