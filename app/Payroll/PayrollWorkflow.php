<?php

namespace App\Payroll;

use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PayrollWorkflow
{
    public function __construct(private PayrollDocuments $documents, private LandBank $bank) {}

    private function seal(array $data): string
    {
        return Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function read(string $payload): array
    {
        return json_decode(Crypt::decryptString($payload), true, 512, JSON_THROW_ON_ERROR);
    }

    private function event(string $id, int $actor, string $action, ?string $note = null): void
    {
        DB::table('payroll_events')->insert(['request_id' => $id, 'actor' => $actor, 'action' => $action, 'note' => $note]);
    }

    public function dispatch(Connection $db, object $employer, int $actor, Collection $people, Request $request, string $action, ManagedRun $service): array
    {
        $id = $employer->id;
        $users = $db->table('users')->where('tenant_id', $employer->bms_tenant_id)->where('role', 'client_admin')->where('status', 'active')->orderBy('name')->pluck('name', 'id');
        abort_unless($users->has($actor), 403);
        $requests = DB::table('payroll_requests')->where('employer_id', $id);
        $policy = DB::table('payroll_policies')->where('employer_id', $id)->first();
        $pending = (clone $requests)->whereIn('state', ['review', 'pending']);
        $directory = $this->documents->directory($id);
        if ($action === 'load') {
            if ($policy?->template) {
                $policy->template = collect($this->read($policy->template))->except('file')->all();
            }
            $queue = $requests->orderByDesc('created_at')->get(['id', 'starts', 'ends', 'maker', 'reviewer', 'approver', 'finance', 'state', 'net', 'run_id', 'reference', 'created_at']);

            return compact('actor', 'users', 'policy', 'queue') + ['directory' => $directory->map(fn ($entry) => $this->documents->masked($entry))];
        }
        if ($action === 'policy') {
            abort_if($policy && $users->has($policy->approver) && $policy->approver !== $actor, 403, 'Only the current final approver can change this workflow.');
            $request->validate(['reviewer' => 'nullable|integer|min:1', 'approver' => 'required|integer|min:1', 'finance' => 'required|integer|min:1', 'revision' => 'required|integer|min:0']);
            abort_if(($policy->revision ?? 0) !== $request->integer('revision'), 409, 'Reload the current approval settings.');
            $roles = ['reviewer' => $request->integer('reviewer') ?: null, 'approver' => $request->integer('approver'), 'finance' => $request->integer('finance')];
            $assigned = array_filter($roles);
            PayInput::check(count(array_unique($assigned)) === count($assigned) && ! array_diff($assigned, $users->keys()->all()), 'Assign distinct active agency admins.');
            $template = $request->filled('file') ? $this->seal($this->bank->template($request)) : $policy?->template;
            DB::table('payroll_policies')->updateOrInsert(['employer_id' => $id], $roles + ['template' => $template, 'actor' => $actor, 'revision' => $request->integer('revision') + 1, 'updated_at' => now()]);

            return ['saved' => true];
        }
        if ($action === 'directory') {
            return $this->documents->save($db, $employer, $actor, $request);
        }
        if ($action === 'payslips') {
            return $this->documents->payslips($id, $request);
        }
        if (in_array($action, ['report', 'filing', 'receipt'], true)) {
            return $this->documents->reports($db, $employer, $actor, $request, $action);
        }
        if ($action === 'submit') {
            PayInput::check($policy !== null, 'Configure the agency approval chain first.');
            abort_if($pending->exists(), 409, 'Finish or withdraw the open payroll first.');
            $roles = array_filter([$policy->reviewer, $policy->approver, $policy->finance]);
            abort_if(in_array($actor, $roles, true), 403, 'A different admin must prepare payroll.');
            PayInput::check(! array_diff($roles, $users->keys()->all()), 'Reassign inactive payroll officers.');
            $request->validate(['fingerprint' => 'required|string|size:64']);
            $preview = $service->process($db, $employer, $actor, $people, $request, false);
            abort_unless(hash_equals($preview['fingerprint'], $request->input('fingerprint')), 409, 'Payroll changed. Recalculate before submitting.');
            $payments = [];
            foreach ($preview['slips'] as $slip) {
                $code = $slip['input']['employee'];
                $amount = $slip['lines']['net'];
                if (! $amount) {
                    continue;
                }
                $entry = $directory->get($preview['review'][$code]['id']);
                PayInput::check(isset($entry['account'],$entry['holder']) && $entry['code'] === $code && $entry['bank'] === 'LANDBANK', "Enter the verified LandBank payroll account for $code.");
                PayInput::check(! isset($payments[$entry['account']]), "Duplicate destination for $code.");
                $payments[$entry['account']] = compact('code', 'amount') + ['account' => $entry['account'], 'holder' => $entry['holder']];
            }
            $payments = array_values($payments);
            $input = $request->only(['starts', 'ends', 'options', 'fingerprint']);
            $uuid = (string) Str::uuid();
            $requests->insert(['id' => $uuid, 'employer_id' => $id, 'starts' => $input['starts'], 'ends' => $input['ends'], 'maker' => $actor, 'reviewer' => $policy->reviewer, 'approver' => $policy->approver, 'finance' => $policy->finance, 'net' => $preview['totals']['net'], 'state' => $policy->reviewer ? 'review' : 'pending', 'payload' => $this->seal(compact('input', 'payments', 'preview'))]);
            $this->event($uuid, $actor, 'submitted');

            return ['id' => $uuid];
        }
        $uuid = $request->validate(['id' => 'required|uuid'])['id'];
        $row = $requests->where('id', $uuid)->first();
        abort_unless($row, 404);
        $data = $this->read($row->payload);
        $payments = $data['payments'];
        if ($action === 'inspect') {
            $editable = $row->maker === $actor && in_array($row->state, ['returned', 'withdrawn'], true);

            return ['draft' => $editable ? $data['input'] : null, 'preview' => $data['preview'], 'payments' => array_map(fn ($p) => $this->documents->masked($p), $payments), 'events' => DB::table('payroll_events')->where('request_id', $uuid)->orderBy('id')->get()];
        }
        if ($action === 'approve' && $row->run_id && $row->approver === $actor) {
            return ['id' => $row->run_id];
        }
        if (in_array($action, ['approve', 'return', 'withdraw', 'review'], true)) {
            abort_unless(in_array($row->state, ['pending', 'review'], true), 409, 'This request is closed.');
            $officer = $row->state === 'review' ? $row->reviewer : $row->approver;
            abort_unless($actor === ($action === 'withdraw' ? $row->maker : $officer), 403, 'Only the assigned officer may perform this step.');
            if ($action === 'return' || $action === 'withdraw') {
                $note = $request->validate(['note' => 'required|string|max:500'])['note'];
                $state = $action === 'return' ? 'returned' : 'withdrawn';
                $requests->update(compact('state'));
                $this->event($uuid, $actor, $state, $note);

                return compact('state');
            }
            abort_unless(($action === 'review') === ($row->state === 'review'), 409, 'Refresh the approval queue.');
            foreach ($payments as $payment) {
                $entry = $directory->get($data['preview']['review'][$payment['code']]['id']);
                abort_unless($entry && $entry['account'] === $payment['account'] && $entry['holder'] === $payment['holder'], 409, 'Bank details changed. Return and resubmit.');
            }
            if ($action === 'review') {
                $requests->update(['state' => 'pending']);
                $this->event($uuid, $actor, 'reviewed');

                return ['state' => 'pending'];
            }
            $approved = Request::create('/', 'POST', $data['input']);
            $run = $service->process($db, $employer, $actor, $people, $approved, true);
            $requests->update(['state' => 'approved', 'run_id' => $run['id']]);
            $this->event($uuid, $actor, 'approved');

            return $run;
        }
        abort_unless($actor === $row->finance, 403, 'Only assigned finance staff can release payroll.');
        abort_unless($row->run_id && in_array($row->state, ['approved', 'exported'], true), 409, 'This batch cannot be released.');
        if ($action === 'bank') {
            if (! isset($data['template'])) {
                PayInput::check((bool) $policy?->template, 'Map a blank LandBank workbook in Settings first.');
                $data['template'] = $this->read($policy->template);
            }
            $file = $this->bank->export($data['template'], $payments, $row->net);
            $requests->update(['state' => 'exported', 'payload' => $this->seal($data)]);
            $this->event($uuid, $actor, 'exported', $data['template']['hash']);

            return $file;
        }
        abort_unless($action === 'settle' && $row->state === 'exported', 409, 'Export the file and confirm bank credit first.');
        $reference = $request->validate(['reference' => 'required|string|max:100', 'amount' => 'required|integer'])['reference'];
        PayInput::check($request->integer('amount') === $row->net, 'The credited amount must equal the full net payroll.');
        abort_if(DB::table('payroll_requests')->where('employer_id', $id)->where('reference', $reference)->exists(), 409, 'Bank reference already used.');
        $requests->update(['state' => 'paid', 'reference' => $reference]);
        $this->event($uuid, $actor, 'paid', $reference);

        return ['state' => 'paid'];
    }
}
