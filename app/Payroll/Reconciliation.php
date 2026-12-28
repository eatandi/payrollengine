<?php

namespace App\Payroll;

use App\Http\Controllers\PayrollController;
use Illuminate\Http\Request;

final class Reconciliation
{
    public function compare(object $employer, array $input, array $approved): array
    {
        PayInput::check(($approved['starts'] ?? null) === $input['starts'] && ($approved['ends'] ?? null) === $input['ends'] && ($approved['employer_id'] ?? null) === $employer->id && is_array($approved['employees'] ?? null), 'Register must match employer and period.');
        $request = Request::create('/api/v1/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($input, JSON_THROW_ON_ERROR));
        $request->attributes->set('employer', $employer);
        $result = app(PayrollController::class)->preview($request);
        $rule = $result['rule'];
        PayInput::check(($approved['profile'] ?? null) === $rule->profile && ($approved['frequency'] ?? null) === $rule->frequency && ($approved['effective'] ?? null) === $rule->effective && ($approved['overtime_bps'] ?? null) === $rule->overtime_bps, 'Policy does not match active regulation.');
        $remaining = [];
        foreach ($approved['employees'] as $entry) {
            $id = $entry['employee'] ?? null;
            PayInput::check(is_string($id) && ! isset($remaining[$id]), 'Invalid or duplicate approved employee.');
            $remaining[$id] = $entry;
        }
        $differences = [];
        foreach ($result['slips'] as $s) {
            $id = $s['input']['employee'];
            $expected = $remaining[$id] ?? [];
            if (! $expected) {
                $differences[] = ['employee' => $id, 'field' => 'missing_from_register'];

                continue;
            }
            unset($remaining[$id],$expected['employee']);
            $actual = ['minutes' => $s['input']['minutes'], 'overtime_minutes' => $s['input']['overtime_minutes']] + $s['lines'];
            $required = ['minutes', 'overtime_minutes', 'regular', 'overtime', 'gross', 'deduction', 'withholding', 'philhealth', 'pagibig', $rule->profile === 'ph-government' ? 'gsis' : 'sss', 'employer_total', 'net'];
            if (isset($s['input']['contract'])) {
                $required = ['minutes', 'overtime_minutes', 'regular', 'premium', 'gross', 'contract_income_tax', 'business_tax', 'deduction', 'net'];
            }
            foreach (array_unique([...$required, ...array_keys($expected)]) as $key) {
                if (! isset($actual[$key]) || ($expected[$key] ?? null) !== $actual[$key]) {
                    $differences[] = ['employee' => $id, 'field' => $key, 'expected' => $expected[$key] ?? null, 'calculated' => $actual[$key] ?? null];
                }
            }
        }
        foreach ($remaining as $entry) {
            $differences[] = ['employee' => $entry['employee'], 'field' => 'missing_from_payroll'];
        }

        return ['matched' => ! $differences, 'count' => $result['count'], 'digest' => $result['digest'], 'differences' => $differences];
    }
}
