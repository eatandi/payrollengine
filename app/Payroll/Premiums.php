<?php

namespace App\Payroll;

final class Premiums
{
    private const RATES = ['ordinary' => 10000, 'rest' => 13000, 'special' => 13000, 'special_rest' => 15000, 'regular_holiday' => 20000, 'regular_holiday_rest' => 26000];

    public static function normalize(array $row, array $out): array
    {
        $parts = $row['premiums'];
        PayInput::check(is_array($parts) && array_is_list($parts) && count($parts) <= count(self::RATES), 'Expected approved premium totals by day type.');
        $available = $out['minutes'];
        if (isset($out['attendance'])) {
            $available = 0;
            foreach ($out['attendance'] as $day) {
                if ($day['state'] === 'complete') {
                    $available += $day['scheduled_min'] - $day['combined_min'];
                }
            }
        }
        $ot = $out['overtime_minutes'];
        $groups = [];
        foreach ($parts as $p) {
            $type = $p['type'] ?? null;
            PayInput::check(is_string($type) && isset(self::RATES[$type]) && ! isset($groups[$type]) && count($p) === 5, 'Invalid or duplicate premium type.');
            $m = PayInput::amount($p, 'minutes', $available);
            $o = PayInput::amount($p, 'overtime_minutes', $ot);
            $groups[$type] = ['type' => $type, 'minutes' => $m, 'overtime_minutes' => $o, 'night_minutes' => PayInput::amount($p, 'night_minutes', $m), 'night_overtime_minutes' => PayInput::amount($p, 'night_overtime_minutes', $o)];
            $available -= $m;
            $ot -= $o;
        }
        ksort($groups);

        return array_values($groups);
    }

    // Return weighted minutes in basis points. Base hours are already in regular pay.
    public static function weights(array $row, int $ordinaryOt): array
    {
        $premium = $night = 0;
        $overtime = $row['overtime_minutes'] * $ordinaryOt;
        foreach ($row['premiums'] ?? [] as $p) {
            $rate = self::RATES[$p['type']];
            $ot = $rate === 10000 ? $ordinaryOt : intdiv($rate * 13, 10);
            $premium += ($rate - 10000) * $p['minutes'];
            $overtime += ($ot - $ordinaryOt) * $p['overtime_minutes'];
            $night += ($rate * $p['night_minutes'] + $ot * $p['night_overtime_minutes']);
        }

        return [$premium, $overtime, $night];
    }
}
