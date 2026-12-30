<?php

// Synthetic values for integration checks; never seeded into operational data.
return [
    'region' => 'Integration test only', 'minimum_wage' => 0,
    'health_cap' => 12000000, 'pension_cap' => 10000000,
    'ptkp_base' => 54000000, 'ptkp_dependent' => 4500000, 'job_cost_cap' => 500000,
    'health_employee_rate' => .01, 'health_employer_rate' => .04,
    'jht_employee_rate' => .02, 'jht_employer_rate' => .037,
    'jp_employee_rate' => .01, 'jp_employer_rate' => .02,
    'jkk_rate' => .0024, 'jkm_rate' => .003, 'job_cost_rate' => .05,
    'late_penalty' => 0, 'absence_penalty' => 0,
    'overtime_divisor' => 173, 'overtime_first' => 1.5, 'overtime_next' => 2, 'thr_multiplier' => 1,
    'ter_brackets' => json_encode(array_fill_keys(['A', 'B', 'C'], [[999999999999, 0]])),
    'annual_brackets' => '[[999999999999,0]]', 'holidays' => '[]', 'overtime_rest_tiers' => '[[24,2]]',
    'source' => 'Synthetic test fixture; not an operational policy',
];
