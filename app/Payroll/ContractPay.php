<?php

namespace App\Payroll;

final class ContractPay
{
    public static function normalize(mixed $c, int $premiumCap): array
    {
        PayInput::check(is_array($c) && in_array($c['type'] ?? null, ['jo', 'cos'], true) && in_array($c['basis'] ?? null, ['daily', 'hourly', 'output'], true), 'Choose JO or COS and a supported billing basis.');
        $contract = ['type' => $c['type'], 'basis' => $c['basis']];
        foreach (['rate' => 1000000000, 'premium_bps' => $premiumCap, 'income_tax_bps' => 10000, 'business_tax_bps' => 10000, 'overtime_pay' => 1000000000] as $field => $limit) {
            $contract[$field] = PayInput::amount($c, $field, $limit);
        }
        PayInput::check($contract['rate'] > 0, 'Enter a positive contract rate.');
        if ($c['basis'] !== 'hourly') {
            $key = $c['basis'] === 'daily' ? 'day_minutes' : 'units';
            $contract[$key] = PayInput::amount($c, $key, $key === 'units' ? 100000 : 1440);
            PayInput::check($contract[$key] > 0, 'Enter approved units or daily minutes.');
        }
        PayInput::check(count($c) === count($contract), 'Unexpected contract fields.');

        return $contract;
    }

    public static function lines(array $row, int $retro): array
    {
        $c = $row['contract'];
        $divisor = $c['day_minutes'] ?? 60;
        $regular = isset($c['units']) ? $c['units'] * $c['rate'] : intdiv($c['rate'] * $row['minutes'] + intdiv($divisor, 2), $divisor);
        PayInput::check($regular <= 1000000000, 'Review amount of approved contract services.');
        $premium = self::portion($regular, $c['premium_bps']);
        $overtime = $c['overtime_pay'];
        $gross = $regular + $premium + $overtime;
        $contract_income_tax = self::portion($gross, $c['income_tax_bps']);
        $business_tax = self::portion($gross, $c['business_tax_bps']);
        $statutory = $contract_income_tax + $business_tax;
        $deduction = $row['deduction'];
        $net = $gross + $retro - $statutory - $deduction;

        return compact('regular', 'premium', 'overtime', 'gross', 'contract_income_tax', 'business_tax', 'statutory', 'deduction', 'retro', 'net') + ['employer_total' => 0, 'allowance' => 0];
    }

    private static function portion(int $amount, int $rate): int
    {
        return intdiv($amount * $rate + 5000, 10000);
    }
}
