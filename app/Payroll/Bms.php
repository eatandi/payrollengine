<?php

namespace App\Payroll;

use Dotenv\Dotenv;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class Bms
{
    public static function read(callable $callback): mixed
    {
        if (! config('database.connections.attendance.url')) {
            PayInput::check(config('database.connections.attendance.local') === true && app()->environment('local'), 'Configure HRIS_READ_URL or opt into the local sibling app.');
            $env = Dotenv::createArrayBacked(dirname(base_path()))->load();
            PayInput::check($env['DB_CONNECTION'] === 'mysql' && in_array($env['DB_HOST'], ['127.0.0.1', 'localhost'], true), 'Only local MySQL supported in sibling mode.');
            config(['database.connections.attendance' => ['driver' => 'mysql', 'host' => $env['DB_HOST'], 'port' => $env['DB_PORT'], 'database' => $env['DB_DATABASE'], 'username' => $env['DB_USERNAME'], 'password' => $env['DB_PASSWORD'], 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]);
        }
        $db = DB::connection('attendance');
        $db->statement('SET SESSION TRANSACTION READ ONLY');

        return $db->transaction(fn () => $callback($db));
    }

    public static function audit(Connection $db, int $tenant, string $month): array
    {
        Validator::make(compact('month'), ['month' => 'required|date_format:Y-m'])->validate();
        $first = $month.'-01';
        $last = (new \DateTimeImmutable($first))->format('Y-m-t');
        $source = fn ($table) => $db->table($table)->where('tenant_id', $tenant);
        $days = $source('dtr_days')->whereBetween('work_date', [$first, $last]);
        $employees = $source('employees')->count();
        $locks = $source('month_locks')->where('month', $first)->whereNull('reopened_at')->count();
        $states = (clone $days)->selectRaw('state,count(*) as total')->groupBy('state')->pluck('total', 'state')->all();
        $flags = $source('dtr_flags')->whereBetween('work_date', [$first, $last])->where('state', 'open')->count();
        $lost = (clone $days)->where('state', 'complete')->sum('combined_min');
        $inconsistent = (clone $days)->where('state', 'complete')->where(function ($q) {
            $q->whereNull('late_min')->orWhereNull('undertime_min')->orWhereRaw('combined_min <> late_min + undertime_min');
        })->count();
        $missing = (clone $days)->where('state', 'complete')->whereNull('combined_min')->count();
        $blockers = [];
        if (! $employees || array_sum($states) !== $employees * (int) substr($last, 8)) {
            $blockers[] = 'Review incomplete roster coverage';
        }
        if (! $employees || $locks !== $employees) {
            $blockers[] = 'Month locks missing';
        }
        if ($flags) {
            $blockers[] = 'Open flags';
        }
        if ($missing || ($states['incomplete'] ?? 0) || ($states['pending'] ?? 0)) {
            $blockers[] = 'Unresolved DTR';
        }
        if ($inconsistent) {
            $blockers[] = 'Lost minutes differ from DTR components';
        }

        return compact('tenant', 'month', 'employees', 'locks', 'states', 'flags', 'lost', 'missing', 'inconsistent', 'blockers');
    }
}
