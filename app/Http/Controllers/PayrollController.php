<?php

namespace App\Http\Controllers;

use App\Payroll\Annual;
use App\Payroll\Calculator;
use App\Payroll\PayInput;
use App\Payroll\Thirteenth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PayrollController extends Controller
{
    public function __construct(private Calculator $calculator) {}

    private function calculate(Request $request): array
    {
        $employer = $request->attributes->get('employer');
        abort_unless($request->isJson(), 415);
        abort_if(array_diff(array_keys($request->json()->all()), ['starts', 'ends', 'employees', 'digest', 'kind']), 422, 'Unexpected payroll fields.');
        $data = $request->validate([
            'kind' => 'sometimes|required|in:regular,thirteenth',
            'starts' => 'required|date_format:Y-m-d|after_or_equal:1900-01-01',
            'ends' => 'required|date_format:Y-m-d|after_or_equal:starts',
            'employees' => 'required|array|list|min:1|max:10000',
        ]);
        $start = $data['starts'];
        $end = $data['ends'];
        $days = (new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days + 1;
        if ($days > 366) {
            throw ValidationException::withMessages(['ends' => 'Maximum period is 366 days.']);
        }
        $rule = DB::table('regulations')->where('employer_id', $employer->id)->where('effective', '<=', $end)->orderByDesc('effective')->first();
        if (! $rule || $rule->effective > $start) {
            throw ValidationException::withMessages(['starts' => 'A single regulation must cover the entire period.']);
        }

        if (($data['kind'] ?? 'regular') === 'thirteenth') {
            PayInput::check($start === $end, 'Use the same date for starts and ends.');
            $december = $this->runs($request)->whereBetween('ends', [substr($end, 0, 4).'-12-01', substr($end, 0, 4).'-12-31']);
            abort_if($december->where(function ($q) use ($end) {
                $q->where('snapshot->kind', 'thirteenth')->orWhere('ends', '>=', $end)
                    ->orWhereRaw("snapshot->'rule'->>'frequency'='biweekly' AND extract(month from ends + 14)=1");
            })->exists(), 409, 'Choose a later payment date before year close. Only one supplemental run per year is supported.');

            return Thirteenth::calculate($data['employees'], $employer, $rule, $end);
        }
        $half = PayInput::half($start, $end, $rule);
        $rows = [];
        foreach ($data['employees'] as $row) {
            PayInput::check(is_array($row), 'Expected employee record.');
            $normalized = PayInput::normalize($row, $start, $end, $rule);
            $id = $normalized['employee'];
            PayInput::check(! isset($rows[$id]), "Duplicate employee $id.");
            $rows[$id] = $normalized;
        }
        ksort($rows, SORT_STRING);
        $pending = [];
        $adjustments = DB::table('payroll_adjustments as a')->join('payruns as r', 'r.id', '=', 'a.run_id')
            ->where('r.employer_id', $employer->id)->where('r.ends', '<', $start)->whereNull('a.paid_in')
            ->orderBy('a.id')->get(['a.employee', 'a.id', 'a.delta']);
        foreach ($adjustments as $a) {
            if (isset($rows[$a->employee])) {
                $pending[$a->employee][$a->id] = json_decode($a->delta)->net;
            }
        }
        $history = [];
        if ($rule->profile !== 'manual') {
            $yearEnd = substr($end, 0, 4).'-12-31';
            abort_if($this->runs($request)->whereRaw("snapshot->>'kind' IS DISTINCT FROM 'thirteenth'")->whereBetween('ends', [$end, $yearEnd])->where('ends', '>', $end)->exists(), 409, 'Post Philippine payroll in chronological order.');
            if ($rule->profile === 'ph-government' || array_column($rows, 'annual') || array_column($rows, 'thirteenth_advance')) {
                $history = Annual::history($employer->id, $end);
            }
        }
        $result = $this->calculator->calculate($rows, $rule, $half, $pending, $history);
        $summary = ['starts' => $start, 'ends' => $end, 'currency' => $employer->currency, 'rule' => $rule, 'version' => 4, 'count' => count($rows), 'totals' => $result['totals']];
        $summary['digest'] = hash('sha256', json_encode([$summary, $result['slips']], JSON_THROW_ON_ERROR));

        return [$summary, $result['slips']];
    }

    public function preview(Request $request)
    {
        [$summary,$slips] = $this->calculate($request);

        return $summary + ['slips' => $slips];
    }

    public function schedule(Request $request)
    {
        $date = $request->validate(['date' => 'required|date_format:Y-m-d'])['date'];
        $rule = DB::table('regulations')->where('employer_id', $request->attributes->get('employer')->id)
            ->where('effective', '<=', $date)->orderByDesc('effective')->first();
        abort_unless($rule?->salary_schedule, 404, 'No grade schedule is configured for that date.');

        return response()->json(['effective' => $rule->effective] + json_decode($rule->salary_schedule, true, 8, JSON_THROW_ON_ERROR))
            ->header('Cache-Control', 'private, no-store');
    }

    public function post(Request $request)
    {
        abort_if(! empty($request->attributes->get('employer')->bms_tenant_id) && ! $request->attributes->get('approved'), 403, 'Use the BMS approval workflow.');
        $digest = $request->validate(['digest' => 'required|string|size:64'])['digest'];

        return DB::transaction(function () use ($request, $digest) {
            $id = $request->attributes->get('employer')->id;
            DB::table('employers')->where('id', $id)->lockForUpdate()->first();
            $prior = $this->runs($request)->whereRaw("snapshot->>'digest' = ?", [$digest])->first();
            if ($prior && isset(json_decode($prior->snapshot)->request_hash) && json_decode($prior->snapshot)->request_hash === $this->hashInput($request)) {
                return ['id' => $prior->id] + json_decode($prior->snapshot, true);
            }
            [$summary,$slips] = $this->calculate($request);
            abort_if($digest !== $summary['digest'], 409, 'Preview has changed.');
            $existing = $this->runs($request)->whereRaw("snapshot->>'kind' IS DISTINCT FROM 'thirteenth'")->where('starts', '<=', $summary['ends'])->where('ends', '>=', $summary['starts'])->first();
            if ($existing) {
                abort_if(json_decode($existing->snapshot)->digest !== $digest, 409, 'Period overlaps a posted run.');

                return ['id' => $existing->id] + $summary;
            }
            $summary['request_hash'] = $this->hashInput($request);
            $run = (string) Str::uuid();
            DB::table('payruns')->insert(['id' => $run, 'employer_id' => $id, 'starts' => $summary['starts'], 'ends' => $summary['ends'], 'snapshot' => json_encode($summary, JSON_THROW_ON_ERROR)]);
            $ids = [];
            foreach ($slips as $slip) {
                foreach ($slip['adjustments'] as $key => $amount) {
                    $ids[] = $key;
                }
            }
            if ($ids) {
                DB::table('payroll_adjustments')->whereIntegerInRaw('id', $ids)->update(['paid_in' => $run]);
            }
            foreach (array_chunk($slips, 500) as $batch) {
                DB::table('payslips')->insert(array_map(fn ($slip) => ['run_id' => $run, 'employee' => $slip['input']['employee'], 'detail' => json_encode($slip, JSON_THROW_ON_ERROR)], $batch));
            }

            return response()->json(['id' => $run] + $summary, 201);
        });
    }

    private function hashInput(Request $request): string
    {
        return hash('sha256', json_encode($request->except('digest'), JSON_THROW_ON_ERROR));
    }

    private function runs(Request $request)
    {
        return DB::table('payruns')->where('employer_id', $request->attributes->get('employer')->id);
    }

    public function index(Request $request)
    {
        return $this->runs($request)->orderByDesc('starts')->simplePaginate(50)->through(fn ($row) => ['id' => $row->id, 'created_at' => $row->created_at] + json_decode($row->snapshot, true));
    }

    public function show(Request $request, string $run)
    {
        $row = $this->runs($request)->where('id', $run)->first();
        abort_unless($row, 404);

        return ['id' => $row->id, 'created_at' => $row->created_at, 'slips' => DB::table('payslips')->where('run_id', $run)->orderBy('employee')->simplePaginate(100)->through(fn ($s) => json_decode($s->detail))] + json_decode($row->snapshot, true);
    }

    public function register(Request $request, string $run)
    {
        $row = $this->runs($request)->where('id', $run)->first();
        abort_unless($row, 404);
        $currency = json_decode($row->snapshot)->currency;

        return response()->streamDownload(function () use ($row, $currency) {
            $out = fopen('php://output', 'wb');
            $fields = ['regular', 'overtime', 'allowance', 'gross', 'sss', 'philhealth', 'pagibig', 'withholding', 'deduction', 'retro', 'net', 'premium', 'night', 'supplement', 'thirteenth', 'employer_sss', 'employer_ec', 'employer_philhealth', 'employer_pagibig', 'employer_total', 'gsis', 'employer_gsis', 'exempt', 'salary_loss', 'gsis_loan', 'midyear', 'year_end', 'cash_gift', 'contract_income_tax', 'business_tax'];
            $annualFields = ['earned', 'entitlement', 'paid', 'taxableBenefit', 'income', 'tax', 'withheld', 'withholding'];
            fputcsv($out, ['employee', 'starts', 'ends', 'currency', ...$fields, 'grade', 'step', 'contract_type', ...array_map(fn ($field) => 'annual_'.$field, $annualFields)], ',', '"', '');
            foreach (DB::table('payslips')->where('run_id', $row->id)->orderBy('employee')->cursor() as $slip) {
                $detail = json_decode($slip->detail, true);
                $lines = $detail['lines'];
                $values = array_map(fn ($field) => bcdiv((string) ($lines[$field] ?? 0), '100', 2), $fields);
                $values[] = $detail['input']['grade'] ?? '';
                $values[] = $detail['input']['step'] ?? '';
                $values[] = $detail['input']['contract']['type'] ?? '';
                foreach ($annualFields as $field) {
                    $values[] = isset($detail['annual'][$field]) ? bcdiv((string) $detail['annual'][$field], '100', 2) : '';
                }
                fputcsv($out, [$slip->employee, $row->starts, $row->ends, $currency, ...$values], ',', '"', '');
            }
            fclose($out);
        }, "register-$run.csv", ['Content-Type' => 'text/csv', 'Cache-Control' => 'private, no-store']);
    }

    public function slip(Request $request, string $run, string $employee)
    {
        $row = $this->runs($request)->where('id', $run)->first();
        abort_unless($row, 404);
        $detail = DB::table('payslips')->where('run_id', $run)->where('employee', $employee)->value('detail');
        abort_unless($detail, 404);

        return ['run' => $run, 'currency' => json_decode($row->snapshot)->currency, 'starts' => $row->starts, 'ends' => $row->ends] + json_decode($detail, true);
    }
}
