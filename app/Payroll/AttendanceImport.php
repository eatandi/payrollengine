<?php

namespace App\Payroll;

use Carbon\CarbonPeriod;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Validator;

final class AttendanceImport
{
    public function inspect(Connection $db, int $tenant, string $start, string $end): array
    {
        $count = (new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days + 1;
        PayInput::check($count <= 31, 'Check one payroll cycle at a time.');
        $from = substr($start, 0, 7).'-01';
        $to = substr($end, 0, 7).'-01';
        $locks = $db->table('month_locks')->where('tenant_id', $tenant)->whereNull('reopened_at')
            ->whereBetween('month', [$from, $to])->get(['employee_id', 'month'])->groupBy('employee_id');
        $flags = $db->table('dtr_flags')->where('tenant_id', $tenant)->where('state', 'open')
            ->whereBetween('work_date', [$start, $end])->pluck('employee_id')->countBy();
        $days = $db->table('dtr_days')->where('tenant_id', $tenant)->whereBetween('work_date', [$start, $end])
            ->orderBy('work_date')->get(['employee_id', 'work_date', 'state'])->groupBy('employee_id');
        $checks = [];
        foreach ($days as $id => $records) {
            $checks[$id] = [
                'locked' => $locks->get($id, collect())->pluck('month')->unique()->count() === ($from === $to ? 1 : 2),
                'flags' => $flags->get($id, 0),
                'missing' => $count - $records->count(),
                'unresolved' => $records->whereNotIn('state', ['complete', 'absent', 'rest', 'excused'])->count(),
                'excused' => $records->where('state', 'excused')->pluck('work_date')->all(),
            ];
        }

        return $checks;
    }

    public function prepare(Connection $db, int $tenant, array $input): array
    {
        Validator::make($input, [
            'starts' => 'required|date_format:Y-m-d', 'ends' => 'required|date_format:Y-m-d|after_or_equal:starts',
            'employees' => 'required|array|list|min:1|max:10000',
        ])->validate();
        $start = $input['starts'];
        $end = $input['ends'];
        $period = CarbonPeriod::create($start, $end);
        PayInput::check((new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days <= 30, 'Import one payroll cycle at a time.');
        $employees = [];
        foreach ($input['employees'] as $row) {
            $code = $row['employee'] ?? null;
            PayInput::check(is_string($code) && ! isset($employees[$code]) && is_array($row['schedule'] ?? null) && ! array_intersect(['minutes', 'overtime_minutes', 'attendance'], array_keys($row)), 'Supply unique employees with schedules only.');
            $employees[$code] = $row;
        }
        foreach (array_chunk(array_keys($employees), 250) as $codes) {
            $ids = $db->table('employees')->where('tenant_id', $tenant)->whereIn('employee_no', array_map('strval', $codes))->pluck('id', 'employee_no');
            $contractCodes = array_filter($codes, fn ($code) => isset($employees[$code]['contract']));
            if ($contractCodes) {
                $types = $db->table('employees')->where('tenant_id', $tenant)->whereIn('employee_no', array_map('strval', array_values($contractCodes)))->pluck('employment_type', 'employee_no');
                foreach ($contractCodes as $code) {
                    PayInput::check(in_array($types->get($code), ['jo', 'cos'], true) && $types->get($code) === ($employees[$code]['contract']['type'] ?? null), 'Contract type does not match BMS.');
                }
            }
            $agencyCodes = array_filter($codes, fn ($code) => isset($employees[$code]['agency']));
            if ($agencyCodes) {
                $ineligible = $db->table('employees')->where('tenant_id', $tenant)
                    ->whereIn('employee_no', array_map('strval', array_values($agencyCodes)))
                    ->whereNotIn('employment_type', ['permanent', 'casual', 'contractual'])->exists();
                PayInput::check(! $ineligible, 'Verify coverage separately for job orders and contracts of service.');
            }
            $source = fn ($table) => $db->table($table)->where('tenant_id', $tenant)->whereIn('employee_id', $ids);
            PayInput::check(! $source('dtr_flags')->whereBetween('work_date', [$start, $end])->where('state', 'open')->exists(), 'Resolve open attendance flags before importing.');
            $locks = $source('month_locks')->whereBetween('month', [substr($start, 0, 7).'-01', $end])->whereNull('reopened_at')->get(['employee_id', 'month'])->keyBy(fn ($r) => $r->employee_id.'|'.$r->month);
            $days = $source('dtr_days')->whereBetween('work_date', [$start, $end])->get(['employee_id', 'work_date', 'state', 'combined_min', 'late_min', 'undertime_min'])->keyBy(fn ($r) => $r->employee_id.'|'.$r->work_date);
            foreach ($codes as $code) {
                $id = $ids->get($code);
                PayInput::check($id !== null, "Unknown employee $code.");
                $schedule = $employees[$code]['schedule'];
                unset($employees[$code]['schedule']);
                foreach ($period as $date) {
                    $key = $date->toDateString();
                    $day = $days->get("$id|$key");
                    PayInput::check($locks->has("$id|".$date->format('Y-m-01')) && $day !== null, "Missing or unlocked attendance for $code on $key.");
                    if ($day->state === 'rest' && ! isset($schedule[$key])) {
                        continue;
                    }
                    $entry = $schedule[$key] ?? null;
                    PayInput::check(is_array($entry) && in_array($day->state, ['complete', 'absent', 'rest', 'excused'], true), "Missing schedule or unresolved day for $code on $key.");
                    $state = $day->state;
                    if ($state === 'complete') {
                        PayInput::check($day->late_min !== null && $day->undertime_min !== null && $day->combined_min !== null && (int) $day->combined_min === $day->late_min + $day->undertime_min, "Check DTR minutes for $code on $key.");
                    }
                    if ($state === 'excused') {
                        $state = $entry['treatment'] ?? null;
                        PayInput::check(in_array($state, ['paid_leave', 'absent'], true), "Specify excused day treatment for $code on $key.");
                        unset($entry['treatment']);
                    }
                    PayInput::check(count($entry) === 2 && ($state !== 'complete' || $day->combined_min !== null), "Check schedule or lost minutes for $code on $key.");
                    $shift = PayInput::amount($entry, 'scheduled_min', 1440);
                    $extra = PayInput::amount($entry, 'approved_ot_min', 1440 - $shift);
                    $employees[$code]['attendance'][] = ['work_date' => $key, 'scheduled_min' => $shift, 'approved_ot_min' => $extra, 'combined_min' => $state === 'complete' ? (int) $day->combined_min : 0, 'state' => $state];
                    unset($schedule[$key]);
                }
                PayInput::check(! $schedule && ! empty($employees[$code]['attendance']), "Check dates for $code.");
            }
        }

        return ['starts' => $start, 'ends' => $end, 'employees' => array_values($employees)];
    }
}
