<?php

namespace App\Http\Controllers;

use App\Payroll\AttendanceImport;
use App\Payroll\Bms;
use App\Payroll\GovernmentPay;
use App\Payroll\ManagedRun;
use App\Payroll\PayInput;
use App\Payroll\PayrollWorkflow;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ManagementController extends Controller
{
    public function __invoke(Request $request, string $action, ManagedRun $service)
    {
        $employer = $request->attributes->get('employer');
        abort_unless($employer->bms_tenant_id && (string) $employer->bms_tenant_id === $request->header('X-Bms-Tenant') && ctype_digit((string) $request->header('X-Bms-Actor')), 403);

        $data = Bms::read(fn (Connection $db) => $this->handle($db, $request, $action, $service));
        $response = isset($data['binary']) ? response($data['binary'], 200, ['Content-Type' => $data['mime']]) : response()->json($data);

        return $response->header('Cache-Control', 'private, no-store');
    }

    public function handle(Connection $db, Request $request, string $action, ManagedRun $service): array
    {
        $employer = $request->attributes->get('employer');
        $id = $employer->id;
        $actor = (int) $request->header('X-Bms-Actor');
        abort_unless($db->table('users')->where('tenant_id', $employer->bms_tenant_id)->where('id', $actor)->where('role', 'client_admin')->where('status', 'active')->exists(), 403);
        if ($action === 'attendance') {
            $dates = $request->validate(['starts' => 'required|date_format:Y-m-d', 'ends' => 'required|date_format:Y-m-d|after_or_equal:starts']);

            return (new AttendanceImport)->inspect($db, $employer->bms_tenant_id, $dates['starts'], $dates['ends']);
        }

        return DB::transaction(function () use ($db, $request, $action, $service, $employer, $id, $actor) {
            DB::table('employers')->where('id', $id)->lockForUpdate()->first();
            $rules = DB::table('regulations')->where('employer_id', $id)->orderByDesc('effective');
            $runs = DB::table('payruns')->where('employer_id', $id);
            if ($action === 'schedule') {
                $data = $request->validate(['source' => 'required|in:national-2026,lgu,agency', 'frequency' => 'required|in:monthly,semi-monthly,biweekly', 'effective' => 'required|date_format:Y-m-d|after_or_equal:2025-01-01', 'authority' => 'nullable|string|max:250', 'cap' => 'nullable|integer|min:0|max:10000', 'rates' => 'nullable|array|max:33']);
                $date = $data['effective'];
                abort_if($runs->where('ends', '>=', $date)->exists() || $rules->where('effective', $date)->exists(), 409, 'Choose a new effective date after posted payroll.');
                $source = $data['source'];
                if ($source === 'national-2026') {
                    PayInput::check(str_starts_with($date, '2026-'), 'NBC 601 requires a 2026 effective date.');
                    $rates = $this->national();
                    $authority = 'DBM NBC 601, Annex A';
                } else {
                    $rates = $data['rates'] ?? [];
                    $authority = trim($data['authority'] ?? '');
                    PayInput::check($authority !== '', 'Enter the approving authority or issuance.');
                }
                $schedule = GovernmentPay::schedule($rates, $source, $authority, $source === 'lgu' ? (int) ($data['cap'] ?? 0) : 2000);
                DB::table('regulations')->insert(['employer_id' => $id, 'effective' => $date, 'frequency' => $data['frequency'], 'profile' => 'ph-government', 'overtime_bps' => 0, 'salary_schedule' => $schedule]);

                return ['saved' => true];
            }
            if ($action === 'history') {
                $run = $request->validate(['run' => 'required|uuid'])['run'];
                $record = $runs->where('id', $run)->first();
                abort_unless($record, 404);

                return json_decode($record->snapshot, true) + ['slips' => DB::table('payslips')->where('run_id', $run)->orderBy('employee')->pluck('detail')->map(fn ($value) => json_decode($value, true)), 'review' => json_decode(DB::table('payroll_reviews')->where('run_id', $run)->value('detail') ?? '[]', true)];
            }
            $people = $db->table('employees')->where('tenant_id', $employer->bms_tenant_id)->whereIn('status', ['active', 'on_leave'])->orderBy('id')->get(['id', 'employee_no', 'first_name', 'last_name', 'employment_type', 'date_hired', 'status'])->keyBy('id');
            $profiles = DB::table('payroll_profiles')->where('employer_id', $id)->get()->keyBy('employee_id');
            foreach ($people as $person) {
                $person->profile = json_decode($profiles[$person->id]->detail ?? 'null', true);
                $person->revision = $profiles[$person->id]->revision ?? 0;
            }
            $workflow = app(PayrollWorkflow::class);
            if ($action === 'load') {
                return $workflow->dispatch($db, $employer, $actor, $people, $request, $action, $service) + ['people' => $people->values(), 'national' => $this->national(),
                    'schedules' => $rules->whereNotNull('salary_schedule')->get()->map(fn ($r) => ['effective' => $r->effective, 'frequency' => $r->frequency] + json_decode($r->salary_schedule, true)),
                    'runs' => $runs->orderByDesc('ends')->get()->map(fn ($r) => ['id' => $r->id, 'starts' => $r->starts, 'ends' => $r->ends, 'net' => json_decode($r->snapshot)->totals->net])];
            }
            if ($action === 'profile') {
                $person = $people->get($request->integer('id'));
                abort_unless($person, 404);
                abort_if($person->revision !== $request->input('revision'), 409, 'Profile changed. Reload the page before editing.');
                $contract = in_array($person->employment_type, ['jo', 'cos'], true);
                $amount = 'required|integer|min:0|max:1000000000';
                $fields = [
                    'day' => 'required|integer|min:1|max:1440',
                    'deductions' => 'present|array|list|max:50', 'deductions.*' => 'array:name,amount,when', 'deductions.*.name' => 'required|string|max:70|distinct:ignore_case', 'deductions.*.amount' => $amount.'|min:1', 'deductions.*.when' => 'required|in:each,close',
                ] + ($contract ? ['basis' => 'required|in:daily,hourly,output', 'rate' => $amount.'|min:1', 'premium' => $amount.'|max:10000', 'income' => $amount.'|max:10000', 'business' => $amount.'|max:10000'] : [
                    'grade' => 'required|integer|between:1,33', 'step' => 'required|integer|between:1,8', 'allowance' => $amount, 'exempt' => $amount.'|lte:allowance',
                    'loans' => 'present|array|list|max:30', 'loans.*' => 'array:reference,due,balance', 'loans.*.reference' => 'required|string|alpha_dash:ascii|max:48|distinct:ignore_case|regex:/^[A-Za-z0-9]/', 'loans.*.due' => $amount.'|min:1', 'loans.*.balance' => $amount,
                ]);
                $detail = $request->validate($fields);
                if (! $contract) {
                    $latest = $rules->first();
                    PayInput::check(isset(json_decode($latest?->salary_schedule ?? '{}', true)['rates'][$detail['grade']][$detail['step'] - 1]), 'Select a grade and step in the latest schedule.');
                }
                $detail['type'] = $person->employment_type;
                DB::table('payroll_profiles')->updateOrInsert(['employer_id' => $id, 'employee_id' => $person->id], ['revision' => $person->revision + 1, 'detail' => json_encode($detail, JSON_THROW_ON_ERROR), 'updated_by' => $actor, 'updated_at' => now()]);

                return ['saved' => true];
            }

            if ($action === 'preview') {
                return $service->process($db, $employer, $actor, $people, $request, false);
            }
            abort_if($action === 'post', 403, 'Submit payroll for approval.');

            return $workflow->dispatch($db, $employer, $actor, $people, $request, $action, $service);
        });
    }

    private function national(): array
    {
        return json_decode(file_get_contents(base_path('examples/national-2026.json')), true, 8, JSON_THROW_ON_ERROR);
    }
}
