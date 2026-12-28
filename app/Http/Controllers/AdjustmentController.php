<?php

namespace App\Http\Controllers;

use App\Payroll\Annual;
use App\Payroll\Calculator;
use App\Payroll\PayInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdjustmentController extends Controller
{
    public function index(Request $request)
    {
        return DB::table('payroll_adjustments as a')->join('payruns as r', 'r.id', '=', 'a.run_id')
            ->where('r.employer_id', $request->attributes->get('employer')->id)
            ->when($request->boolean('pending'), fn ($q) => $q->whereNull('paid_in'))
            ->select('a.*')->orderByDesc('a.id')->simplePaginate(50)->through(function ($a) {
                $a->corrected = json_decode($a->corrected);
                $a->delta = json_decode($a->delta);

                return $a;
            });
    }

    public function save(Request $request, Calculator $calculator)
    {
        abort_unless($request->isJson(), 415);
        $data = $request->validate(['run_id' => 'required|uuid', 'reason' => 'required|string|max:500', 'replacement' => 'required|array', 'digest' => 'sometimes|required|string|size:64']);

        return DB::transaction(function () use ($request, $data, $calculator) {
            $employer = $request->attributes->get('employer')->id;
            if (isset($data['digest'])) {
                DB::table('employers')->where('id', $employer)->lockForUpdate()->first();
            }
            $run = DB::table('payruns')->where('employer_id', $employer)->where('id', $data['run_id'])->first();
            abort_unless($run, 404);
            abort_if((json_decode($run->snapshot)->kind ?? null) === 'thirteenth', 409, 'Reconcile supplemental payments at year close.');
            $rule = json_decode($run->snapshot)->rule;
            $rule->profile ??= 'manual';
            $rule->frequency ??= 'period';
            $row = PayInput::normalize($data['replacement'], $run->starts, $run->ends, $rule);
            $employee = $row['employee'];
            $detail = DB::table('payslips')->where('run_id', $run->id)->where('employee', $employee)->value('detail');
            abort_unless($detail, 404);
            $history = DB::table('payroll_adjustments')->where('run_id', $run->id)->where('employee', $employee);
            if (isset($data['digest'])) {
                $retry = (clone $history)->where('digest', $data['digest'])->first();
                if ($retry) {
                    abort_if($retry->reason !== $data['reason'] || json_decode($retry->corrected, true)['input'] != $row, 409);

                    return ['id' => $retry->id, 'delta' => json_decode($retry->delta)];
                }
            }
            $previous = $history->orderByDesc('id')->first();
            $before = json_decode($previous?->corrected ?? $detail, true)['lines'];
            // Incoming settlements belong to older periods and are never reversed here.
            $before['net'] -= $before['retro'] ?? 0;
            $before['retro'] = 0;
            $history = [];
            if ($rule->profile !== 'manual') {
                $closed = DB::table('payslips as s')->join('payruns as r', 'r.id', '=', 's.run_id')
                    ->where('r.employer_id', $employer)->where('s.employee', $employee)
                    ->where('r.ends', '>', $run->ends)->where('r.ends', '<=', substr($run->ends, 0, 4).'-12-31')
                    ->whereRaw("s.detail->>'annual' IS NOT NULL")->exists();
                abort_if($closed, 409, 'This employee has a later annual reconciliation. An amended year is required.');
                if ($rule->profile === 'ph-government' || isset($row['annual']) || isset($row['thirteenth_advance'])) {
                    $history = Annual::history($employer, $run->ends);
                }
            }
            $original = json_decode($detail, true);
            PayInput::check(($original['input']['contract']['type'] ?? null) === ($row['contract']['type'] ?? null), 'Corrections cannot switch employment type.');
            if ($rule->profile === 'ph-government') {
                $old = $original['input']['agency'] ?? [];
                $new = $row['agency'] ?? [];
                PayInput::check(($old['bonus'] ?? null) == ($new['bonus'] ?? null) && ($old['loans'] ?? []) == ($new['loans'] ?? []), 'Posted benefit and loan instructions require a separate authorized amendment.');
            }
            $before['basic_earned'] ??= $before['regular'];
            $corrected = $calculator->calculate([$row], $rule, PayInput::half($run->starts, $run->ends, $rule), [], $history)['slips'][0];
            PayInput::check(($before['gsis_loan'] ?? 0) === ($corrected['lines']['gsis_loan'] ?? 0), 'The correction changes collected GSIS payments. Reconcile the remittance first.');
            $delta = [];
            foreach ($corrected['lines'] as $key => $amount) {
                $delta[$key] = $amount - ($before[$key] ?? 0);
            }
            $digest = hash('sha256', json_encode([$run->id, $previous?->id, $data['reason'], $corrected, $delta], JSON_THROW_ON_ERROR));
            if (isset($data['digest'])) {
                abort_if($data['digest'] !== $digest, 409, 'Preview the latest correction.');
            }
            PayInput::check((bool) array_filter($delta), 'No payroll change.');
            if (! isset($data['digest'])) {
                return compact('corrected', 'delta', 'digest');
            }
            $id = DB::table('payroll_adjustments')->insertGetId(['run_id' => $run->id, 'employee' => $employee, 'reason' => $data['reason'], 'digest' => $digest, 'corrected' => json_encode($corrected, JSON_THROW_ON_ERROR), 'delta' => json_encode($delta, JSON_THROW_ON_ERROR)]);

            return response()->json(compact('id', 'delta', 'digest'), 201);
        });
    }
}
