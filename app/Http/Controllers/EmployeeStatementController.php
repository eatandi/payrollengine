<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EmployeeStatementController extends Controller
{
    public function __invoke(Request $request)
    {
        $token = $request->bearerToken();
        abort_unless($token, 401);
        $access = DB::table('employee_access as a')->join('employers as e', 'e.id', '=', 'a.employer_id')
            ->where('a.token_hash', hash('sha256', $token))->where('a.expires_at', '>', now())
            ->first(['a.employer_id', 'a.employee', 'e.name', 'e.currency']);
        abort_unless($access, 401);
        $slips = DB::table('payslips as s')->join('payruns as r', 's.run_id', '=', 'r.id')
            ->where('r.employer_id', $access->employer_id)->where('s.employee', $access->employee)
            ->orderByDesc('r.ends')->simplePaginate(12, ['r.starts', 'r.ends', 's.detail'])
            ->through(function ($row) {
                $slip = json_decode($row->detail, true);

                return ['starts' => $row->starts, 'ends' => $row->ends, 'grade' => $slip['input']['grade'] ?? null, 'step' => $slip['input']['step'] ?? null, 'classification' => $slip['input']['contract']['type'] ?? null, 'loans' => $slip['loans'] ?? [], 'lines' => $slip['lines'], 'annual' => $slip['annual'] ?? null, 'awards' => $slip['awards'] ?? [], 'minutes' => $slip['input']['minutes'], 'overtime_minutes' => $slip['input']['overtime_minutes']];
            });

        return response()->json(['employer' => $access->name, 'employee' => $access->employee, 'currency' => $access->currency, 'slips' => $slips->items(), 'more' => $slips->hasMorePages()])->header('Cache-Control', 'private, no-store');
    }
}
