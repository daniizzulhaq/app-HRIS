<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->shift(fn (CarbonImmutable $month) => [$month->day(10), $month->endOfMonth(), null]);
    }

    public function down(): void
    {
        $this->shift(fn (CarbonImmutable $month) => [$month->endOfMonth(), $month->day(10), $month]);
    }

    // Only generated agenda rows still on the old default deadline are moved; manual adjustments are kept.
    private function shift(callable $dates): void
    {
        $rows = DB::table('compliance_reports')->where('type', 'Laporan Limbah B3')
            ->whereNotNull('reporting_year')->whereIn('reporting_slot', ['Q1', 'Q2', 'Q3', 'Q4'])->get();
        foreach ($rows as $row) {
            $month = CarbonImmutable::create((int) $row->reporting_year, ((int) substr($row->reporting_slot, 1)) * 3 + 1, 1);
            [$from, $to, $opens] = $dates($month);
            if ($row->deadline !== $from->toDateString()) continue;
            DB::table('compliance_reports')->where('id', $row->id)->update([
                'deadline' => $to->toDateString(), 'opens_at' => $opens?->toDateString(), 'updated_at' => now(),
            ]);
        }
    }
};
