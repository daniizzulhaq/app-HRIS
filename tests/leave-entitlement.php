<?php

require __DIR__.'/../vendor/autoload.php';

use App\Support\LeaveEntitlement;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
    $checks++; echo 'PASS: '.$message.PHP_EOL;
}
$employee = fn (string $joined, int $quota = 12) => (object)['joined_at' => $joined, 'leave_quota' => $quota];

$june = $employee('2025-06-10');
check(LeaveEntitlement::forYear($june, 2025)['days'] === 0, 'No annual leave in the first year of work');
$first = LeaveEntitlement::forYear($june, 2026);
check($first['days'] === 6 && $first['prorated'] && $first['from']->toDateString() === '2026-07-01', 'Joined June 2025: 6 days valid from July 2026');
$full = LeaveEntitlement::forYear($june, 2027);
check($full['days'] === 12 && !$full['prorated'] && $full['from']->toDateString() === '2027-01-01', 'Full 12 days from January 2027');
check(LeaveEntitlement::forYear($employee('2025-01-15'), 2026)['days'] === 11 && LeaveEntitlement::usableFrom($employee('2025-01-15'), 2026) === '2026-02-01', 'Joined January: 11 days from February');
$december = LeaveEntitlement::forYear($employee('2025-12-01'), 2026);
check($december['days'] === 0 && $december['from'] === null, 'Joined December: nothing until the next January');
check(LeaveEntitlement::forYear($employee('2025-06-10', 6), 2026)['days'] === 3, 'Proration follows the employee quota');
check(LeaveEntitlement::forYear($employee('2020-03-01'), 2026)['days'] === 12, 'Long-serving employee gets the full quota');
echo $checks.' checks passed'.PHP_EOL;
