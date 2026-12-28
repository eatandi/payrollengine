<?php

namespace Tests\Feature;

use App\Payroll\AttendanceImport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AttendanceImportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_locked_records_only(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TEMP TABLE employees AS SELECT 1 AS tenant_id, 5 AS id, '001' AS employee_no;
CREATE TEMP TABLE month_locks AS SELECT 1 AS tenant_id, 5 AS employee_id, date '2026-01-01' AS month, null::timestamp AS reopened_at;
CREATE TEMP TABLE dtr_flags AS SELECT 2 AS tenant_id, 5 AS employee_id, date '2026-01-01' AS work_date, 'open' AS state;
CREATE TEMP TABLE dtr_days AS SELECT 1 AS tenant_id, 5 AS employee_id, date '2026-01-01' AS work_date, 'complete' AS state, 20 AS combined_min, 15 AS late_min, 5 AS undertime_min;
SQL);
        $data = ['starts' => '2026-01-01', 'ends' => '2026-01-01', 'employees' => [['employee' => '001', 'hourly' => 10000, 'allowance' => 0, 'deduction' => 0, 'schedule' => ['2026-01-01' => ['scheduled_min' => 480, 'approved_ot_min' => 30]]]]];
        $read = fn () => (new AttendanceImport)->prepare(DB::connection(), 1, $data);
        $this->assertSame(20, $read()['employees'][0]['attendance'][0]['combined_min']);
        DB::table('dtr_flags')->update(['tenant_id' => 1]);
        try {
            $read();
            $this->fail('Open flags must block payroll.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('flags', $e->getMessage());
        }
        DB::table('dtr_flags')->update(['state' => 'resolved']);
        DB::table('month_locks')->update(['reopened_at' => now()]);
        $this->expectException(ValidationException::class);
        $read();
    }
}
