<?php

namespace App\Payroll;

use Illuminate\Validation\ValidationException;

final class PayInput
{
    public static function check(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['employees' => $message]);
        }
    }

    public static function amount(array $row, string $key, int $max = 1000000000): int
    {
        $v = $row[$key] ?? null;
        self::check(is_int($v) && $v >= 0 && $v <= $max, "Expected integer $key between 0 and $max.");

        return $v;
    }

    public static function half(string $starts, string $ends, object $rule): string
    {
        $month = substr($starts, 0, 7);
        $last = (new \DateTimeImmutable($starts))->format('Y-m-t');
        if ($rule->frequency === 'biweekly' && (new \DateTimeImmutable($starts))->modify('+13 days')->format('Y-m-d') === $ends) {
            return (new \DateTimeImmutable($ends))->modify('+14 days')->format('Y-m') !== substr($ends, 0, 7) ? 'bi-close' : 'bi';
        }
        if ($rule->frequency === 'period') {
            return 'period';
        }
        if ($rule->frequency === 'monthly' && $starts === "$month-01" && $ends === $last) {
            return 'monthly';
        }
        if ($rule->frequency === 'semi-monthly') {
            if ($starts === "$month-01" && $ends === "$month-15") {
                return 'first';
            }
            if ($starts === "$month-16" && $ends === $last) {
                return 'second';
            }
        }
        throw ValidationException::withMessages(['starts' => 'Dates must match the regulation calendar.']);
    }

    public static function normalize(array $row, string $start, string $end, object $rule): array
    {
        $id = $row['employee'] ?? null;
        self::check(is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $id), 'Invalid employee code.');
        $days = (new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days + 1;
        $out = ['employee' => $id];
        $contract = $rule->profile === 'ph-government' && array_key_exists('contract', $row);
        if ($rule->profile === 'ph-government' && ! $contract) {
            $row = GovernmentPay::salary($row, $rule);
            if (isset($rule->salary_schedule)) {
                $out['grade'] = $row['grade'];
                $out['step'] = $row['step'];
            }
        }
        if ($contract) {
            $out['contract'] = ContractPay::normalize($row['contract'], json_decode($rule->salary_schedule ?? '{}', true, 8, JSON_THROW_ON_ERROR)['premiumCap'] ?? 2000);
        } elseif (array_key_exists('salary', $row)) {
            self::check($rule->frequency !== 'period', 'Choose a payroll calendar for monthly salaries.');
            $out['salary'] = self::amount($row, 'salary');
            self::check($out['salary'] > 0, 'Salary must be positive.');
            $out['scheduled_minutes'] = self::amount($row, 'scheduled_minutes', 1440 * $days);
            self::check($out['scheduled_minutes'] > 0, 'A salary requires scheduled minutes.');
        } else {
            $out['hourly'] = self::amount($row, 'hourly', 10000000);
        }
        $expected = array_keys($out);
        if (array_key_exists('attendance', $row)) {
            $list = $row['attendance'];
            self::check(is_array($list) && array_is_list($list) && count($list) > 0 && count($list) <= $days, 'Provide scheduled attendance days.');
            $dates = [];
            $scheduled = $minutes = $ot = 0;
            foreach ($list as $day) {
                $date = is_array($day) ? ($day['work_date'] ?? null) : null;
                self::check(is_string($date) && $date >= $start && $date <= $end && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8), (int) $date) && ! isset($dates[$date]), 'Invalid or duplicate attendance date.');
                $state = $day['state'] ?? null;
                self::check(count($day) === 5 && in_array($state, ['complete', 'absent', 'paid_leave', 'rest'], true), "Unresolved attendance on $date.");
                $shift = self::amount($day, 'scheduled_min', 1440);
                $lost = self::amount($day, 'combined_min', $shift);
                $extra = self::amount($day, 'approved_ot_min', 1440 - $shift);
                self::check(($shift === 0) === ($state === 'rest') && ($state === 'complete' || $lost === 0) && (! $extra || in_array($state, ['complete', 'rest'], true)), "Inconsistent time on $date.");
                $scheduled += $shift;
                $minutes += $state === 'absent' ? 0 : $shift - $lost;
                $ot += $extra;
                $dates[$date] = ['work_date' => $date, 'state' => $state, 'scheduled_min' => $shift, 'combined_min' => $lost, 'approved_ot_min' => $extra];
            }
            ksort($dates);
            $out['attendance'] = array_values($dates);
            $expected[] = 'attendance';
            self::check(! isset($out['salary']) || $scheduled === $out['scheduled_minutes'], 'Attendance does not cover the salary schedule.');
            $out['minutes'] = $minutes;
            $out['overtime_minutes'] = $ot;
        } else {
            foreach (['minutes', 'overtime_minutes'] as $key) {
                $out[$key] = self::amount($row, $key, $days * 1440);
                $expected[] = $key;
            }
        }
        self::check($days * 1440 >= $out['minutes'] + $out['overtime_minutes'] && $out['minutes'] <= ($out['scheduled_minutes'] ?? PHP_INT_MAX) && (($out['hourly'] ?? 1) > 0 || ! ($out['minutes'] + $out['overtime_minutes'])), 'Invalid rate or minutes.');
        foreach (['allowance', 'deduction'] as $key) {
            $out[$key] = self::amount($row, $key);
            $expected[] = $key;
        }
        $public = $rule->profile === 'ph-government';
        if ($contract) {
            self::check(! $out['allowance'] && ! array_diff(array_keys($row), $expected) && (($out['overtime_minutes'] === 0) === ($out['contract']['overtime_pay'] === 0)), 'Check contract fields, overtime, and zero allowance.');

            return $out;
        }
        if ($public) {
            $out['agency'] = GovernmentPay::agency($row, $out, $start, $end, self::half($start, $end, $rule));
            $expected[] = 'agency';
        }
        if (($public || $rule->profile === 'ph-private') && ! in_array(self::half($start, $end, $rule), ['first', 'bi'], true)) {
            $b = $row['monthly_bases'] ?? null;
            self::check(is_array($b) && count($b) === 3, 'Supply full-month insurance, PhilHealth and Pag-IBIG bases.');
            foreach ([$public ? 'gsis' : 'sss', 'philhealth', 'pagibig'] as $k) {
                $out['monthly_bases'][$k] = self::amount($b, $k);
                self::check($out['monthly_bases'][$k] > 0, 'Monthly bases must be positive.');
            }
            $expected[] = 'monthly_bases';
        }
        if ($public || $rule->profile === 'ph-private') {
            if (! $public && array_key_exists('premiums', $row)) {
                $out['premiums'] = Premiums::normalize($row, $out);
                $expected[] = 'premiums';
            }
            if (array_key_exists('nonbasic_minutes', $row)) {
                $out['nonbasic_minutes'] = self::amount($row, 'nonbasic_minutes', $out['minutes']);
                $expected[] = 'nonbasic_minutes';
            }
            $close = substr($end, 5, 2) === '12' && in_array(self::half($start, $end, $rule), ['monthly', 'second', 'bi-close'], true);
            if ($close) {
                $opening = $row['annual'] ?? null;
                self::check(is_array($opening) && count($opening) === count(Annual::OPENING), "Confirm external annual balances for $id.");
                foreach (Annual::OPENING as $key) {
                    $out['annual'][$key] = self::amount($opening, $key, 100000000000);
                }
                $expected[] = 'annual';
                self::check(! $public || $opening['thirteenth_paid'] === 0, 'Private 13th-month credits do not apply to this profile.');
            } elseif (! $public && array_key_exists('thirteenth_advance', $row)) {
                $out['thirteenth_advance'] = self::amount($row, 'thirteenth_advance', 9000000);
                $expected[] = 'thirteenth_advance';
            }
        }
        self::check(! array_diff(array_keys($row), $expected), "Unexpected fields for $id.");

        return $out;
    }
}
