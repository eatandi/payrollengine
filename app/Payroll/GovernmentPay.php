<?php

namespace App\Payroll;

final class GovernmentPay
{
    public static function schedule(mixed $rates, string $source, string $authority, int $premiumCap): string
    {
        PayInput::check(is_array($rates) && $rates !== [], 'Expected salary grades with ordered step amounts in centavos.');
        foreach ($rates as $grade => $steps) {
            PayInput::check(is_int($grade) && $grade >= 1 && $grade <= 33 && is_array($steps) && array_is_list($steps) && count($steps) >= 1 && count($steps) <= 8, 'Invalid salary grade or steps.');
            $previous = 0;
            foreach ($steps as $rate) {
                PayInput::check(is_int($rate) && $rate >= $previous && $rate > 0 && $rate <= 1000000000, 'Salary steps must be positive and nondecreasing.');
                $previous = $rate;
            }
        }

        return json_encode(compact('source', 'authority', 'rates', 'premiumCap'), JSON_THROW_ON_ERROR);
    }

    public static function salary(array $row, object $rule): array
    {
        if (! isset($rule->salary_schedule)) {
            return $row;
        }
        $grade = PayInput::amount($row, 'grade', 33);
        $step = PayInput::amount($row, 'step', 8);
        $rates = json_decode($rule->salary_schedule, true, 8, JSON_THROW_ON_ERROR)['rates'];
        $salary = $rates[$grade][$step - 1] ?? null;
        PayInput::check($salary !== null && (! array_key_exists('salary', $row) || $salary === $row['salary']), 'Unknown salary grade/step or mismatched rate.');
        $row['salary'] = $salary;

        return $row;
    }

    public static function agency(array $row, array $out, string $start, string $end, string $half): array
    {
        $a = $row['agency'] ?? null;
        PayInput::check(isset($out['salary']) && is_array($a) && ($a['coverage'] ?? null) === 'gsis-regular', 'Expected a salaried regular GSIS member.');
        $missed = $out['scheduled_minutes'] - $out['minutes'];
        $result = ['coverage' => 'gsis-regular', 'leave_credit_minutes' => PayInput::amount($a, 'leave_credit_minutes', $missed),
            'overtime_pay' => PayInput::amount($a, 'overtime_pay'), 'exempt_allowance' => PayInput::amount($a, 'exempt_allowance', $out['allowance'])];
        $unpaid = $missed - $result['leave_credit_minutes'];
        if (array_key_exists('salary_loss', $a)) {
            $result['salary_loss'] = PayInput::amount($a, 'salary_loss', $out['salary']);
        } else {
            $day = PayInput::amount($a, 'workday_minutes', 1440);
            PayInput::check($day > 0, 'Supply minutes per day for the 22-day LWOP calculation.');
            $result['workday_minutes'] = $day;
            $result['salary_loss'] = intdiv($out['salary'] * $unpaid + 11 * $day, 22 * $day);
        }
        PayInput::check(($unpaid === 0) === ($result['salary_loss'] === 0) && ($out['overtime_minutes'] === 0) === ($result['overtime_pay'] === 0), 'Check leave and approved overtime.');
        if (array_key_exists('bonus', $a)) {
            $result['bonus'] = self::bonus($a['bonus'], $end, $half);
        }
        if (array_key_exists('loans', $a)) {
            PayInput::check(in_array($half, ['monthly', 'second', 'bi-close'], true) && is_array($a['loans']) && array_is_list($a['loans']) && count($a['loans']) <= 30, 'Provide monthly GSIS billing at the last cutoff only.');
            $loans = [];
            foreach ($a['loans'] as $loan) {
                $ref = $loan['reference'] ?? null;
                PayInput::check(is_string($ref) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,47}$/D', $ref) && count($loan) === 3 && ! isset($loans[$ref]), 'Invalid or duplicate loan reference.');
                $due = PayInput::amount($loan, 'due');
                $balance = PayInput::amount($loan, 'balance');
                PayInput::check($due > 0 && $balance > 0, 'Provide the current billed installment and outstanding amount.');
                $loans[$ref] = ['reference' => $ref, 'due' => $due, 'balance' => $balance];
            }
            $result['loans'] = array_values($loans);
        }
        PayInput::check(! array_diff(array_keys($a), array_keys($result)), 'Unknown agency fields or conflicting leave methods.');

        return $result;
    }

    private static function bonus(mixed $b, string $end, string $half): array
    {
        PayInput::check(is_array($b) && is_bool($b['active'] ?? null), 'Confirm employment at the bonus cutoff.');
        $months = PayInput::amount($b, 'service_months', 10);
        $pay = PayInput::amount($b, 'cutoff_salary');
        $kind = $b['kind'] ?? null;
        $date = substr($end, 5);
        PayInput::check($pay > 0 && in_array($kind, ['midyear', 'year_end'], true), 'Provide the authorized cutoff salary and bonus kind.');
        if ($kind === 'midyear') {
            PayInput::check(count($b) === 5 && $date >= '05-15' && $months >= 4 && $b['active'] && ($b['satisfactory'] ?? null) === true, 'Midyear bonus needs four months of service, active May 15 and satisfactory rating.');
        } else {
            $firstNovember = substr($date, 0, 2) === '11' && ($half === 'monthly' || $half === 'first' || ($half === 'bi' && (int) substr($date, 3) <= 14));
            PayInput::check(count($b) === 4 && ($b['active'] ? $firstNovember : ($date <= '10-31' && $months >= 4 && $months <= 9)), 'Use first November payroll for active staff or the approved separation period.');
        }
        ksort($b);

        return $b;
    }

    public static function awards(array $agency, array $history): array
    {
        $b = $agency['bonus'] ?? null;
        if (! $b) {
            return [0, 0, 0];
        }
        if ($b['kind'] === 'midyear') {
            PayInput::check(empty($history['midyear']), 'Midyear bonus already posted.');

            return [$b['cutoff_salary'], 0, 0];
        }
        PayInput::check(empty($history['gift']), 'Year-end award already posted.');
        $months = $b['service_months'];
        if ($months < 4) {
            return [0, 0, ($months + 1) * 50000];
        }
        $pct = $b['active'] ? 100 : [4 => 50, 60, 70, 80, 90, 95][$months];

        return [0, intdiv($b['cutoff_salary'] * $pct + 50, 100), 5000 * $pct];
    }

    public static function collect(array $loans, int $net, int $earlier): array
    {
        $available = max(0, min($net, $net + $earlier - 500000));
        $payments = [];
        $total = 0;
        foreach ($loans as $item) {
            $due = min($item['balance'], $item['due']);
            $paid = min($available, $due);
            $payments[] = $item + ['paid' => $paid, 'deferred' => $due - $paid, 'remaining' => $item['balance'] - $paid];
            $total += $paid;
            $available -= $paid;
        }

        return [$total, $payments];
    }
}
