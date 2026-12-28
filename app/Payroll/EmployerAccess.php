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
        $employer = DB::table('employers')->select('id', 'currency')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($employer, 401);
        $request->attributes->set('employer', $employer);

        return $next($request);
    }
}
