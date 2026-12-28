<?php

// Loaded inside the BMS authenticated tenant route group.
use App\Domain\Tenancy\Tenancy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

Route::get('payroll', function (Request $request) {
    abort_unless($request->user()->role === 'client_admin' && (int) $request->user()->tenant_id === app(Tenancy::class)->id(), 403);

    return response(view()->file(base_path('payroll engine/resources/views/management.blade.php')))->header('Cache-Control', 'private, no-store');
})->name('payroll.index');

Route::post('payroll/{action}', function (Request $request, string $action) {
    $tenant = app(Tenancy::class)->id();
    $user = $request->user();
    abort_unless($user->role === 'client_admin' && (int) $user->tenant_id === $tenant, 403);
    $path = storage_path("app/private/payroll-$tenant.key");
    if (! is_readable($path)) {
        return response()->json(['message' => 'Payroll is not linked to this office. Contact the BMS administrator.'], 503);
    }
    $client = Http::baseUrl(config('payroll.url').'/api/v1')->withoutRedirecting()->timeout(120)->acceptJson()
        ->withHeaders(['X-Bms-Tenant' => (string) $tenant, 'X-Bms-Actor' => (string) $user->id])->withToken(trim(file_get_contents($path)));
    try {
        if ($action === 'register') {
            $run = $request->validate(['run' => 'required|uuid'])['run'];
            $result = $client->get("runs/$run/register");
        } elseif ($action === 'filing') {
            $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];
            $result = $client->get("filings/$month");
        } else {
            $result = $client->post("management/$action", $request->except('_token'));
        }
    } catch (ConnectionException) {
        return response()->json(['message' => 'Payroll service unavailable. Check run history before retrying a post.'], 503);
    }
    if (! $result->successful()) {
        $safe = in_array($result->status(), [409, 422], true);

        return response()->json(['message' => $safe ? $result->json('message') : 'Payroll request failed. Check service access and run history.'], $safe ? $result->status() : 502);
    }

    return response($result->body(), 200, ['Content-Type' => $result->header('Content-Type'), 'Cache-Control' => 'private, no-store']);
})->whereIn('action', ['load', 'attendance', 'schedule', 'profile', 'preview', 'post', 'history', 'register', 'filing'])->name('payroll.action');
