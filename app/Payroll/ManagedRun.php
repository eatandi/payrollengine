<?php

namespace App\Payroll;

use App\Http\Controllers\PayrollController;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ManagedRun
{
    public function __construct(private PayrollController $payroll, private AttendanceImport $attendance) {}

    public function process(Connection $db, object $employer, int $actor, Collection $people, Request $request, bool $post): array
    {
        $data = $request->validate(['starts' => 'required|date_format:Y-m-d', 'ends' => 'required|date_format:Y-m-d|after_or_equal:starts', 'options' => 'sometimes|array', 'options.*' => 'array', 'fingerprint' => ($post ? 'required' : 'sometimes').'|string|size:64']);
        $start = $data['starts'];
        $end = $data['ends'];
        $id = $employer->id;
        $tenant = $employer->bms_tenant_id;
        if ($post) {
            $prior = DB::table('payroll_reviews')->where('employer_id', $id)->where('fingerprint', $data['fingerprint'])->value('run_id');
            if ($prior) {
                return ['id' => $prior];
            }
        }
        abort_if(DB::table('payruns')->where('employer_id', $id)->where('ends', '>=', $start)->exists(), 409, 'Start after the last posted payroll.');
        $rule = DB::table('regulations')->where('employer_id', $id)->where('effective', '<=', $end)->latest('effective')->first();
        PayInput::check($rule?->salary_schedule && $rule->effective <= $start && $rule->profile === 'ph-government', 'Set a government salary schedule covering this entire period.');
        $close = in_array(PayInput::half($start, $end, $rule), ['monthly', 'second', 'bi-close'], true);
        $days = $db->table('dtr_days')->where('tenant_id', $tenant)->whereBetween('work_date', [$start, $end])->orderBy('work_date')->get(['employee_id', 'work_date', 'state'])->groupBy('employee_id');
        $rows = $review = $byCode = [];
        foreach ($people as $person) {
            if ($person->date_hired > $end) {
                continue;
            }
            $code = $person->employee_no;
            $profile = $person->profile;
            PayInput::check($profile && $profile['type'] === $person->employment_type, "Configure the current pay profile for $code.");
            $options = $data['options'][$person->id] ?? [];
            $deductions = array_values(array_filter($profile['deductions'], fn ($item) => $close || $item['when'] === 'each'));
            $review[$code] = ['id' => $person->id, 'name' => $person->last_name.', '.$person->first_name, 'revision' => $person->revision, 'deductions' => $deductions];
            $byCode[$code] = $person;
            $row = ['employee' => $code, 'deduction' => array_sum(array_column($deductions, 'amount')), 'allowance' => $profile['allowance'] ?? 0, 'schedule' => []];
            $overrides = $options['days'] ?? [];
            PayInput::check(is_array($overrides), 'Invalid daily entries.');
            foreach ($days->get($person->id, []) as $day) {
                $date = $day->work_date;
                $entry = $overrides[$date] ?? [];
                unset($overrides[$date]);
                PayInput::check(is_array($entry), "Invalid override on $date.");
                if ($day->state === 'rest' && ! $entry) {
                    continue;
                }
                $shift = ['scheduled_min' => $day->state === 'rest' ? 0 : ($entry['minutes'] ?? $profile['day']), 'approved_ot_min' => $entry['ot'] ?? 0];
                if ($day->state === 'excused') {
                    $shift['treatment'] = $entry['treatment'] ?? null;
                } else {
                    PayInput::check(empty($entry['treatment']), "Only excused days need treatment for $code on $date.");
                }
                $row['schedule'][$date] = $shift;
            }
            PayInput::check(! $overrides, "Review dates without DTR for $code.");
            $ot = $options['otPay'] ?? 0;
            if (isset($profile['basis'])) {
                $contract = ['type' => $profile['type'], 'basis' => $profile['basis'], 'rate' => $profile['rate'], 'premium_bps' => $profile['premium'], 'income_tax_bps' => $profile['income'], 'business_tax_bps' => $profile['business'], 'overtime_pay' => $ot];
                if ($contract['basis'] === 'daily') {
                    $contract['day_minutes'] = $profile['day'];
                } elseif ($contract['basis'] === 'output') {
                    $contract['units'] = $options['units'] ?? null;
                }
                $row['contract'] = $contract;
            } else {
                $row['grade'] = $profile['grade'];
                $row['step'] = $profile['step'];
                $salary = GovernmentPay::salary($row, $rule)['salary'];
                $agency = ['coverage' => 'gsis-regular', 'leave_credit_minutes' => $options['leave'] ?? 0, 'workday_minutes' => $profile['day'], 'overtime_pay' => $ot, 'exempt_allowance' => $profile['exempt']];
                if (isset($options['bonus'])) {
                    $agency['bonus'] = $options['bonus'];
                }
                if ($close) {
                    $agency['loans'] = array_values(array_filter($profile['loans'], fn ($loan) => $loan['balance'] > 0));
                    foreach (['gsis', 'philhealth', 'pagibig'] as $key) {
                        $row['monthly_bases'][$key] = $options[$key] ?? $salary;
                    }
                    if (substr($end, 5, 2) === '12') {
                        PayInput::check(is_array($options['annual'] ?? null), "Confirm external annual balances for $code, including zero balances.");
                        $row['annual'] = $options['annual'] + ['thirteenth_paid' => 0];
                    }
                }
                $row['agency'] = $agency;
            }
            $rows[] = $row;
        }
        $body = $this->attendance->prepare($db, $tenant, ['starts' => $start, 'ends' => $end, 'employees' => $rows]);
        foreach ($body['employees'] as &$employee) {
            if (isset($employee['agency'])) {
                $employee['scheduled_minutes'] = array_sum(array_column($employee['attendance'], 'scheduled_min'));
            }
        }
        unset($employee);
        $internal = Request::create('/api/v1/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $internal->attributes->set('employer', $employer);
        $preview = $this->payroll->preview($internal);
        $fingerprint = hash('sha256', json_encode([$id, $preview['digest'], $review], JSON_THROW_ON_ERROR));
        if (! $post) {
            return $preview + compact('fingerprint', 'review');
        }
        abort_unless(hash_equals($fingerprint, $data['fingerprint']), 409, 'Payroll changed. Review a fresh preview.');
        $internal->merge(['digest' => $preview['digest']]);
        $internal->attributes->set('approved', true);
        $result = $this->payroll->post($internal);
        $run = $result->getData(true)['id'];
        DB::table('payroll_reviews')->insert(['run_id' => $run, 'employer_id' => $id, 'actor' => $actor, 'fingerprint' => $fingerprint, 'detail' => json_encode($review, JSON_THROW_ON_ERROR)]);
        foreach ($preview['slips'] as $slip) {
            if (empty($slip['loans'])) {
                continue;
            }
            $person = $byCode[$slip['input']['employee']];
            $remaining = array_column($slip['loans'], 'remaining', 'reference');
            $profile = $person->profile;
            foreach ($profile['loans'] as &$loan) {
                $loan['balance'] = $remaining[$loan['reference']] ?? $loan['balance'];
            }
            unset($loan);
            DB::table('payroll_profiles')->where('employer_id', $id)->where('employee_id', $person->id)->update(['detail' => json_encode($profile, JSON_THROW_ON_ERROR), 'revision' => $person->revision + 1, 'updated_by' => $actor, 'updated_at' => now()]);
        }

        return ['id' => $run];
    }
}
