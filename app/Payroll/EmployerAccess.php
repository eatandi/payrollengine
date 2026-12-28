<?php

namespace App\Payroll;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EmployerAccess
{
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken();
        abort_unless($token, 401);
        $employer = DB::table('employers')->select('id', 'currency', 'bms_tenant_id')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($employer, 401);
        if ($employer->bms_tenant_id || $request->hasHeader('X-Bms-Tenant')) {
            abort_unless($employer->bms_tenant_id && (string) $employer->bms_tenant_id === $request->header('X-Bms-Tenant'), 403);
        }
        $request->attributes->set('employer', $employer);

        return $next($request);
    }
}
