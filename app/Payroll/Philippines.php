<?php

namespace App\Payroll;

// Employee shares for ordinary covered private employees. All values in centavos.
final class Philippines
{
    // BIR Annex E tuples are [threshold, fixed tax, marginal percent].
    // Doubling weekly thresholds and fixed amounts avoids rounding half-cent weekly wages.
    private const BI = [[30769200, 8471130, 35], [7692400, 1548090, 30], [3077000, 394240, 25], [1538400, 86520, 20], [961600, 0, 15]];

    private const MONTHLY = [[66666700, 18354180, 35], [16666700, 3354180, 30], [6666700, 854180, 25], [3333300, 187500, 20], [2083300, 0, 15]];

    private const SEMI = [[33333300, 9177070, 35], [8333300, 1677070, 30], [3333300, 427070, 25], [1666700, 93750, 20], [1041700, 0, 15]];

    public static function employer(array $row): array
    {
        $employer_gsis = $employer_sss = $employer_ec = $employer_philhealth = $employer_pagibig = 0;
        if (isset($row['monthly_bases'])) {
            $b = $row['monthly_bases'];
            if (isset($b['gsis'])) {
                $employer_gsis = intdiv($b['gsis'] * 12 + 50, 100);
                $employer_ec = 10000;
            } else {
                $credit = self::credit($b['sss']);
                $employer_sss = intdiv($credit, 10);
                $employer_ec = $credit >= 1500000 ? 3000 : 1000;
            }
            $salary = max(1000000, min(10000000, $b['philhealth']));
            $employer_philhealth = intdiv($salary + 10, 20) - intdiv($salary + 20, 40);
            $employer_pagibig = intdiv(min(1000000, $b['pagibig']) * 2 + 50, 100);
        }

        return compact('employer_gsis', 'employer_sss', 'employer_ec', 'employer_philhealth', 'employer_pagibig');
    }

    private static function credit(int $salary): int
    {
        return max(500000, min(3500000, intdiv($salary + 25000, 50000) * 50000));
    }

    public static function deductions(int $gross, array $row, string $half): array
    {
        $gsis = $sss = $philhealth = $pagibig = $withholding = 0;
        if (! in_array($half, ['first', 'bi'], true)) {
            $b = $row['monthly_bases'];
            if (isset($b['gsis'])) {
                $gsis = intdiv($b['gsis'] * 9 + 50, 100);
            } else {
                $sss = intdiv(self::credit($b['sss']), 20);
            }
            $philhealth = intdiv(max(1000000, min(10000000, $b['philhealth'])) + 20, 40);
            $pagibig = intdiv(min(1000000, $b['pagibig']) * ($b['pagibig'] <= 150000 ? 1 : 2) + 50, 100);
        }
        $taxable = max(0, $gross - $sss - $gsis - $philhealth - $pagibig);
        foreach (($half === 'monthly' ? self::MONTHLY : (str_starts_with($half, 'bi') ? self::BI : self::SEMI)) as [$floor,$base,$percent]) {
            if ($taxable >= $floor) {
                $withholding = $base + intdiv(($taxable - $floor) * $percent + 50, 100);
                break;
            }
        }

        return compact('gsis', 'sss', 'philhealth', 'pagibig', 'withholding');
    }
}
