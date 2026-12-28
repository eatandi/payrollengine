<?php

namespace App\Payroll;

final class Calculator
{
    public function calculate(array $rows, object $rule, string $half, array $pending = [], array $history = []): array
    {
        $program = json_decode($rule->formulas ?? '[]', true, 32, JSON_THROW_ON_ERROR);
        $totals = [];
        $slips = [];
        foreach ($rows as $row) {
            $id = $row['employee'];
            $adjustments = $pending[$id] ?? [];
            $retro = array_sum($adjustments);
            $awards = $loans = [];
            $annual = null;
            if (isset($row['contract'])) {
                $lines = ContractPay::lines($row, $retro);
                PayInput::check($lines['net'] >= 0, "Deductions exceed contract pay for $id.");
            } else {
                if (isset($row['salary'])) {
                    $base = $row['salary'];
                    $divisor = match ($half) {
                        'first','second' => 2,
                        'bi','bi-close' => 26,
                        default => 1,
                    };
                    if ($divisor === 26) {
                        $base *= 12;
                    }
                    $denominator = $row['scheduled_minutes'] * $divisor;
                } else {
                    $base = $row['hourly'];
                    $denominator = 60;
                }
                $regular = $this->pay($base, $row['minutes'], 10000, $denominator);
                // Allocate an odd cent to the first half so two full halves reconcile.
                if ($half === 'second' && isset($row['salary']) && $row['minutes'] === $row['scheduled_minutes']) {
                    $regular = intdiv($base, 2);
                }
                [$premiumWeight,$otWeight,$nightWeight] = Premiums::weights($row, $rule->overtime_bps);
                $overtime = $this->pay($base, 1, $otWeight, $denominator);
                $premium = $this->pay($base, 1, $premiumWeight, $denominator);
                $night = $this->pay($base, 1, $nightWeight, $denominator * 10);
                $government = $rule->profile === 'ph-government';
                $exempt = $row['agency']['exempt_allowance'] ?? 0;
                if ($government) {
                    $regular = ($half === 'second' ? intdiv($base, 2) : $this->pay($base, 1, 10000, $divisor)) - $row['agency']['salary_loss'];
                    PayInput::check($regular >= 0, 'Agency loss exceeds scheduled salary.');
                    $overtime = $row['agency']['overtime_pay'];
                }
                $basic_earned = ($row['nonbasic_minutes'] ?? 0) === 0 ? $regular : $this->pay($base, $row['minutes'] - $row['nonbasic_minutes'], 10000, $denominator);
                $allowance = $row['allowance'];
                $deduction = $row['deduction'];
                $awards = Formulas::run($program, compact('regular', 'overtime', 'premium', 'night', 'allowance') + $row);
                $supplement = array_sum($awards);
                $gross = $regular + $overtime + $premium + $night + $allowance + $supplement;
                [$midyear,$year_end,$cash_gift] = GovernmentPay::awards($row['agency'] ?? [], $history[$id] ?? []);
                $benefits = $midyear + $year_end + $cash_gift;
                $benefit_exempt = min($benefits, max(0, 9000000 - ($history[$id]['benefits'] ?? 0)));
                $gross += $benefits;
                $exempt += $benefit_exempt;
                $ph = $government || $rule->profile === 'ph-private';
                $stat = $ph ? Philippines::deductions($gross - $exempt, $row, $half) : [];
                $company = $ph ? Philippines::employer($row) : [];
                $employer_total = array_sum($company);
                $annual = null;
                $thirteenth = $row['thirteenth_advance'] ?? 0;
                if (isset($row['annual'])) {
                    $annual = Annual::reconcile($row['annual'], $history[$id] ?? [], $basic_earned, $gross - $exempt - $stat['sss'] - $stat['gsis'] - $stat['philhealth'] - $stat['pagibig'], $government);
                    $stat['withholding'] = $annual['withholding'];
                    $thirteenth = $annual['thirteenth'];
                } elseif ($thirteenth) {
                    PayInput::check(($history[$id]['paid'] ?? 0) + $thirteenth <= 9000000, 'Advance exceeds supported benefit ceiling.');
                }
                $gross += $thirteenth;
                $statutory = array_sum($stat);

                $net = $gross - $deduction - $statutory + $retro;
                [$gsis_loan,$loans] = GovernmentPay::collect($row['agency']['loans'] ?? [], $net, $history[$id]['month_net'] ?? 0);
                $net -= $gsis_loan;
                $salary_loss = $row['agency']['salary_loss'] ?? 0;
                PayInput::check($net >= 0, "Deductions exceed pay for $id.");
                $lines = compact('regular', 'overtime', 'allowance', 'gross', 'deduction', 'statutory', 'retro', 'net', 'basic_earned', 'exempt', 'premium', 'night', 'supplement', 'thirteenth', 'employer_total') + $stat + $company;
                if ($government) {
                    $lines += compact('salary_loss', 'gsis_loan', 'midyear', 'year_end', 'cash_gift', 'benefit_exempt');
                }
            }
            foreach ($lines as $code => $value) {
                $totals[$code] = ($totals[$code] ?? 0) + $value;
                PayInput::check(abs($totals[$code]) <= 9007199254740991, 'Total exceeds safe display range.');
            }
            $slip = ['input' => $row, 'lines' => $lines, 'adjustments' => $adjustments, 'awards' => $awards, 'annual' => $annual];
            if ($loans) {
                $slip['loans'] = $loans;
            }
            $slips[] = $slip;
        }

        return compact('totals', 'slips');
    }

    private function pay(int $base, int $minutes, int $bps, int $divisor): int
    {
        $numerator = bcmul((string) ($base * $minutes), (string) $bps, 0);

        return (int) bcdiv(bcadd($numerator, (string) ($divisor * 5000), 0), (string) ($divisor * 10000), 0);
    }
}
