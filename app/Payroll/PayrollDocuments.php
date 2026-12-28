<?php

namespace App\Payroll;

use Dompdf\Dompdf;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PayrollDocuments
{
    public function directory(int $id): Collection
    {
        return DB::table('payroll_directory')->where('employer_id', $id)->orderBy('employee_id')->get()->mapWithKeys(fn ($row) => [$row->employee_id => ['revision' => $row->revision] + json_decode(Crypt::decryptString($row->detail), true, 512, JSON_THROW_ON_ERROR)]);
    }

    public function masked(array $entry): array
    {
        foreach (['account', 'tin', 'gsis', 'pin', 'mid', 'pen', 'hdmf'] as $field) {
            if (! empty($entry[$field])) {
                $entry[$field] = '••••'.substr($entry[$field], -4);
            }
        }

        return $entry;
    }

    public function save(Connection $db, object $employer, int $actor, Request $request): array
    {
        $request->validate(['employee' => 'required|integer|min:0', 'revision' => 'required|integer|min:0']);
        $key = $request->integer('employee');
        $id = $employer->id;
        $current = $this->directory($id)->get($key, []);
        abort_if(($current['revision'] ?? 0) !== $request->integer('revision'), 409, 'Directory changed. Reload and review the current record.');
        unset($current['revision']);
        $identifier = 'nullable|string|max:40|regex:/^[a-zA-Z0-9][a-zA-Z0-9 -]+$/D';
        $rules = ['tin' => $identifier, 'gsis' => $identifier];
        if ($key) {
            $person = $db->table('employees')->where('tenant_id', $employer->bms_tenant_id)->where('id', $key)->first();
            abort_unless($person, 404);
            $rules += ['pin' => $identifier, 'mid' => $identifier, 'bank' => $identifier, 'account' => 'nullable|string|regex:/^[0-9]{6,34}$/D', 'holder' => "nullable|string|max:100|regex:/^[\pL\pN][\pL\pM\pN .,'&-]*$/uD"];
            $current['code'] = $person->employee_no;
        } else {
            $rules += ['address' => 'nullable|string|max:250', 'pen' => $identifier, 'hdmf' => $identifier];
        }
        $changed = array_filter($request->validate($rules), fn ($value) => $value !== null && $value !== '');
        PayInput::check((bool) $changed, 'Enter updated details.');
        if (array_intersect(['bank', 'account', 'holder'], array_keys($changed))) {
            PayInput::check(isset($changed['bank'],$changed['account'],$changed['holder']), 'Confirm the bank code, account number and holder together.');
        }
        DB::table('payroll_directory')->updateOrInsert(['employer_id' => $id, 'employee_id' => $key], ['detail' => Crypt::encryptString(json_encode($changed + $current, JSON_THROW_ON_ERROR)), 'actor' => $actor, 'updated_at' => now(), 'revision' => $request->integer('revision') + 1]);

        return ['saved' => true];
    }

    public function payslips(int $id, Request $request): array
    {
        $params = $request->validate(['run' => 'required|uuid', 'employee' => 'nullable|string|max:64']);
        $run = DB::table('payruns')->where('id', $params['run'])->where('employer_id', $id)->first();
        abort_unless($run, 404);
        $review = json_decode(DB::table('payroll_reviews')->where('run_id', $run->id)->value('detail') ?? '[]', true);
        $query = DB::table('payslips')->where('run_id', $run->id)->orderBy('employee');
        if (isset($params['employee'])) {
            $query->where('employee', $params['employee']);
        }
        $rows = $query->get()->map(fn ($r) => json_decode($r->detail, true));
        abort_if($rows->isEmpty(), 404);
        $employer = DB::table('employers')->where('id', $id)->value('name');
        $pdf = new Dompdf;
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('payslips', compact('rows', 'review', 'run', 'employer'))->render(), 'UTF-8');
        $pdf->render();

        return ['binary' => $pdf->output(), 'mime' => 'application/pdf'];
    }

    public function reports(Connection $db, object $employer, int $actor, Request $request, string $action): array
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];
        $id = $employer->id;
        $details = $this->directory($id);
        $directory = $details->get(0, []);
        $people = $db->table('employees')->where('tenant_id', $employer->bms_tenant_id)->orderBy('id')->get(['id', 'employee_no', 'first_name', 'last_name']);
        foreach ($people as $person) {
            $entry = $details->get($person->id, []);
            $directory['members'][$person->employee_no] = ['last' => $person->last_name, 'first' => $person->first_name] + array_intersect_key($entry, array_flip(['tin', 'gsis', 'pin', 'mid']));
        }
        $book = (new FilingWorkbook)->posted($id, $month, $directory);
        if ($action === 'filing') {
            ob_start();
            try {
                (new Xlsx($book))->save('php://output');

                return ['binary' => ob_get_contents(), 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
            } finally {
                ob_end_clean();
                $book->disconnectWorksheets();
            }
        }
        $issues = [];
        foreach (['tin', 'gsis', 'pen', 'hdmf', 'address'] as $field) {
            if (empty($directory[$field])) {
                $issues[] = "Office missing $field";
            }
        }
        $hash = hash_init('sha256');
        $totals = [];
        foreach ($book->getWorksheetIterator() as $sheet) {
            $title = $sheet->getTitle();
            $rows = $sheet->toArray(null, false, false);
            hash_update($hash, json_encode([$title, $rows], JSON_THROW_ON_ERROR));
            foreach (array_slice($rows, 1) as $row) {
                if ($title === 'Exceptions') {
                    $issues[] = $row[0].' · '.$row[1];
                }
                if ($title === 'JO and COS' && ! $row[3]) {
                    $issues[] = $row[0].' · Missing contract TIN';
                }
                $amount = match ($title) {
                    'GSIS remittance' => $row[8],
                    'GSIS loans' => $row[6],
                    'PhilHealth EPRS' => $row[7],
                    'Pag-IBIG MCRF' => $row[8] + $row[9],
                    'BIR 1601-C' => (string) $row[0] === '25' ? $row[2] : 0,
                    'JO and COS' => $row[8] + $row[9],
                    default => null,
                };
                if ($amount !== null) {
                    $totals[$title] = ($totals[$title] ?? 0) + (int) round($amount * 100);
                }
            }
        }
        $fingerprint = hash_final($hash);
        $log = DB::table('payroll_filings')->where('employer_id', $id)->where('month', $month);
        if ($action === 'receipt') {
            $record = $request->validate(['agency' => 'required|in:BIR,GSIS,PhilHealth,Pag-IBIG', 'reference' => 'required|string|max:100', 'fingerprint' => 'required|string|size:64']);
            abort_unless(hash_equals($fingerprint, $record['fingerprint']), 409, 'Report changed. Refresh and reconcile before recording.');
            PayInput::check(! $issues, 'Resolve report exceptions first.');
            abort_if((clone $log)->where('fingerprint', $fingerprint)->where('agency', $record['agency'])->exists(), 409, 'Receipt already recorded.');
            DB::table('payroll_filings')->insert($record + ['employer_id' => $id, 'actor' => $actor, 'month' => $month]);
        }

        return compact('issues', 'totals', 'fingerprint', 'month') + ['receipts' => $log->orderByDesc('id')->get()];
    }
}
