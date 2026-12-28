<?php

namespace App\Payroll;

final class Thirteenth
{
    public static function calculate(array $rows, object $employer, object $rule, string $date): array
    {
        PayInput::check($rule->profile === 'ph-private' && substr($date, 5, 2) === '12' && (int) substr($date, 8) <= 24, 'Use a December 1–24 payment date and a Philippine private regulation.');
        $history = Annual::history($employer->id, substr($date, 0, 4).'-12-31');
        $slips = [];
        $total = 0;
        foreach ($rows as $row) {
            $id = $row['employee'] ?? null;
            PayInput::check(is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $id) && ! isset($slips[$id]) && count($row) === 4, 'Provide unique employee codes and three balances.');
            $opening = PayInput::amount($row, 'opening_basic', 100000000000);
            $projected = PayInput::amount($row, 'remaining_basic', 10000000000);
            $paid = PayInput::amount($row, 'external_paid', 10000000000);
            $earned = ($history[$id]['basic'] ?? 0) + $opening + $projected;
            $prior = ($history[$id]['paid'] ?? 0) + $paid;
            $entitlement = intdiv($earned + 6, 12);
            $amount = $entitlement - $prior;
            PayInput::check($amount > 0, "No 13th-month balance for $id.");
            $total += $amount;
            $slips[$id] = ['input' => ['employee' => $id, 'opening_basic' => $opening, 'remaining_basic' => $projected, 'external_paid' => $paid, 'minutes' => 0, 'overtime_minutes' => 0],
                'lines' => self::lines($amount), 'calculation' => compact('earned', 'prior', 'entitlement'), 'adjustments' => []];
        }
        ksort($slips, SORT_STRING);
        $slips = array_values($slips);
        $summary = ['kind' => 'thirteenth', 'starts' => $date, 'ends' => $date, 'rule' => $rule, 'currency' => $employer->currency, 'version' => 3, 'count' => count($rows), 'totals' => self::lines($total)];
        $summary['digest'] = hash('sha256', json_encode([$summary, $slips], JSON_THROW_ON_ERROR));

        return [$summary, $slips];
    }

    private static function lines(int $amount): array
    {
        return ['thirteenth' => $amount, 'gross' => $amount, 'net' => $amount, 'regular' => 0, 'basic_earned' => 0, 'deduction' => 0, 'statutory' => 0, 'employer_total' => 0, 'retro' => 0];
    }
}
