<?php

namespace App\Payroll;

use Illuminate\Support\Facades\DB;

final class Annual
{
    private const LIMIT = 9000000;

    public const OPENING = ['basic', 'taxable', 'withheld', 'benefits', 'thirteenth_paid'];

    public static function tax(int $income): int
    {
        foreach ([[800000000, 220250000, 35], [200000000, 40250000, 30], [80000000, 10250000, 25], [40000000, 2250000, 20], [25000000, 0, 15]] as [$floor,$base,$rate]) {
            if ($income >= $floor) {
                return $base + intdiv(($income - $floor) * $rate + 50, 100);
            }
        }

        return 0;
    }

    public static function history(int $employer, string $end): array
    {
        $from = substr($end, 0, 4).'-01-01';
        $rows = DB::select(<<<'SQL'
WITH records AS (
 SELECT s.employee,r.ends,COALESCE(
 (SELECT a.corrected FROM payroll_adjustments a WHERE a.run_id=s.run_id AND a.employee=s.employee ORDER BY a.id DESC LIMIT 1),
 s.detail)->'lines' AS l
 FROM payslips s JOIN payruns r ON r.id=s.run_id
 WHERE r.employer_id=? AND r.ends>=? AND (r.ends<? OR
   (r.snapshot->>'kind'='thirteenth' AND r.ends<=?))
)
SELECT employee,
 sum(COALESCE((l->>'midyear')::bigint,0)) AS midyear,
 sum(COALESCE((l->>'cash_gift')::bigint,0)) AS gift,
 sum(COALESCE((l->>'benefit_exempt')::bigint,0)) AS benefits,
 sum(CASE WHEN ends>=? THEN (l->>'net')::bigint ELSE 0 END) AS month_net,
 sum(COALESCE((l->>'basic_earned')::bigint,(l->>'regular')::bigint)) AS basic,
 sum((l->>'gross')::bigint-COALESCE((l->>'thirteenth')::bigint,0)-COALESCE((l->>'gsis')::bigint,0)-COALESCE((l->>'exempt')::bigint,0)
 -COALESCE((l->>'sss')::bigint,0)-COALESCE((l->>'philhealth')::bigint,0)-COALESCE((l->>'pagibig')::bigint,0)) AS taxable,
 sum(COALESCE((l->>'withholding')::bigint,0)) AS withheld,
 sum(COALESCE((l->>'thirteenth')::bigint,0)) AS paid
FROM records WHERE NOT jsonb_exists(l,'contract_income_tax') GROUP BY employee
SQL, [$employer, $from, $end, substr($end, 0, 4).'-12-31', substr($end, 0, 7).'-01']);
        $history = [];
        foreach ($rows as $r) {
            $history[$r->employee] = ['midyear' => (int) $r->midyear, 'gift' => (int) $r->gift, 'benefits' => (int) $r->benefits, 'month_net' => (int) $r->month_net, 'basic' => (int) $r->basic, 'taxable' => (int) $r->taxable, 'withheld' => (int) $r->withheld, 'paid' => (int) $r->paid];
        }

        return $history;
    }

    public static function reconcile(array $opening, array $history, int $basic, int $taxable, bool $government = false): array
    {
        $earned = $opening['basic'] + ($history['basic'] ?? 0) + $basic;
        $entitlement = $government ? 0 : intdiv($earned + 6, 12);
        $paid = ($history['paid'] ?? 0) + $opening['thirteenth_paid'];
        PayInput::check($entitlement >= $paid, '13th-month advances exceed entitlement. Reconcile before closing.');
        $thirteenth = $entitlement - $paid;
        $external = $opening['benefits'] + $opening['thirteenth_paid'];
        $taxableBenefit = max(0, $external + ($history['paid'] ?? 0) + $thirteenth - self::LIMIT) - max(0, $external - self::LIMIT);
        if ($government) {
            $taxableBenefit = max(0, ($history['benefits'] ?? 0) + min($external, self::LIMIT) - self::LIMIT);
        }
        $income = max(0, $opening['taxable'] + ($history['taxable'] ?? 0) + $taxable + $taxableBenefit);
        $tax = self::tax($income);
        $withheld = $opening['withheld'] + ($history['withheld'] ?? 0);
        $withholding = $tax - $withheld;

        return compact('earned', 'entitlement', 'paid', 'thirteenth', 'taxableBenefit', 'income', 'tax', 'withheld', 'withholding');
    }
}
