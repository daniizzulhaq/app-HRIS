<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PerformanceService
{
    public function score(string $direction, float $target, float $actual): int
    {
        if ($direction === 'higher') {
            if ($target <= 0) {
                throw ValidationException::withMessages(['target' => 'Target semakin tinggi harus lebih dari nol.']);
            }
            $score = $actual / $target * 100;
        } else {
            // A zero-defect target awards 100 only when there are no defects.
            $score = $target == 0 ? ($actual == 0 ? 100 : 0) : ($actual == 0 ? 100 : $target / $actual * 100);
        }

        return (int) round(min(100, max(0, $score)));
    }

    public function assertWeights($rows): void
    {
        if ($rows->isEmpty() || abs((float) $rows->sum('weight') - 100) > 0.001) {
            throw ValidationException::withMessages(['weight' => 'Total bobot indikator harus tepat 100%.']);
        }
    }

    public function rows(int $employee, string $period)
    {
        return DB::table('performance_reviews')->where('employee_id', $employee)->where('period', $period)->whereNotNull('indicator_id')->orderBy('id');
    }
}
