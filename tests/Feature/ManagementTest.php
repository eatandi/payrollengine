<?php

namespace Tests\Feature;

use App\Http\Controllers\ManagementController;
use App\Payroll\ManagedRun;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ManagementTest extends TestCase
{
    use DatabaseTransactions;

    private object $employer;

    protected function setUp(): void
    {
        parent::setUp();
        $id = DB::table('employers')->insertGetId(['name' => 'Test LGU', 'currency' => 'PHP', 'bms_tenant_id' => 23, 'token_hash' => hash('sha256', 'test-bms')]);
        $this->employer = (object) ['id' => $id, 'currency' => 'PHP', 'bms_tenant_id' => 23];
        DB::unprepared(<<<'SQL'
CREATE TEMP TABLE employees AS SELECT 23 tenant_id, 9 id, '001' employee_no, 'A' first_name, 'B' last_name, 'permanent' employment_type, 'active' status, null::date date_hired;
INSERT INTO employees SELECT 24, 10, '002','C','D','permanent','active',null;
CREATE TEMP TABLE month_locks AS SELECT 23 tenant_id, 9 employee_id, date '2026-01-01' AS month, null::timestamp AS reopened_at;
CREATE TEMP TABLE dtr_flags (tenant_id int,employee_id int,work_date date,state text);
CREATE TEMP TABLE dtr_days AS SELECT 23 tenant_id, 9 employee_id, date '2026-01-01'+i work_date, 'complete' state, 0 combined_min, 0 late_min, 0 undertime_min FROM generate_series(0,30) i;
SQL);
    }

    private function manage(string $action, array $data = []): array
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_BMS_ACTOR' => '51'], json_encode($data));
        $request->attributes->set('employer', $this->employer);

        return app(ManagementController::class)->handle(DB::connection(), $request, $action, app(ManagedRun::class));
    }

    public function test_access_requires_matching_bms_tenant_and_actor(): void
    {
        $this->postJson('/api/v1/management/load')->assertUnauthorized();
        $this->withToken('test-bms')->withHeader('X-Bms-Tenant', '24')->postJson('/api/v1/management/load')->assertForbidden();
        $this->withHeader('X-Bms-Tenant', '23')->postJson('/api/v1/management/load')->assertForbidden();
        $this->assertCount(1, $this->manage('load')['people']);
        $this->expectException(HttpException::class);
        $this->manage('profile', ['id' => 10]);
    }

    public function test_post_rechecks_review_and_settles_billed_loans_once(): void
    {
        $this->manage('schedule', ['source' => 'lgu', 'frequency' => 'monthly', 'effective' => '2026-01-01', 'authority' => 'Ordinance 1', 'rates' => [1 => [3000000, 3100000]]]);
        $profile = ['id' => 9, 'revision' => 0, 'day' => 480, 'grade' => 1, 'step' => 2, 'allowance' => 10000, 'exempt' => 0,
            'deductions' => [['name' => 'Union', 'when' => 'each', 'amount' => 1015]],
            'loans' => [['reference' => 'ABC', 'balance' => 500000, 'due' => 100000]]];
        $this->manage('profile', $profile);
        $period = ['starts' => '2026-01-01', 'ends' => '2026-01-31'];
        $review = $this->manage('preview', $period);
        $this->assertSame(3100000, $review['slips'][0]['input']['salary']);
        $this->assertSame(1015, $review['totals']['deduction']);
        $this->assertSame(100000, $review['totals']['gsis_loan']);
        $profile['revision'] = 1;
        $profile['deductions'][0]['name'] = 'Cooperative';
        $this->manage('profile', $profile);
        try {
            $this->manage('post', $period + ['fingerprint' => $review['fingerprint']]);
            $this->fail('Stale review accepted');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(500000, $this->manage('load')['people'][0]->profile['loans'][0]['balance']);
        $post = $period + ['fingerprint' => $this->manage('preview', $period)['fingerprint']];
        $run = $this->manage('post', $post);
        $this->assertSame($run, $this->manage('post', $post));
        $this->assertSame(400000, $this->manage('load')['people'][0]->profile['loans'][0]['balance']);
        $this->assertSame('Cooperative', $this->manage('history', ['run' => $run['id']])['review']['001']['deductions'][0]['name']);
    }

    public function test_contract_uses_approved_units_and_locked_attendance(): void
    {
        DB::table('employees')->where('id', 9)->update(['employment_type' => 'jo']);
        $this->manage('schedule', ['source' => 'national-2026', 'frequency' => 'semi-monthly', 'effective' => '2026-01-01']);
        $this->manage('profile', ['id' => 9, 'revision' => 0, 'day' => 480, 'basis' => 'output', 'rate' => 100000, 'income' => 0, 'business' => 0, 'premium' => 0, 'deductions' => []]);
        $period = ['starts' => '2026-01-01', 'ends' => '2026-01-15', 'options' => [9 => ['units' => 3]]];
        $this->assertSame(300000, $this->manage('preview', $period)['totals']['net']);
        DB::table('month_locks')->update(['reopened_at' => now()]);
        $check = $this->manage('attendance', $period);
        $this->assertFalse($check[9]['locked']);
        $this->assertSame(0, $check[9]['missing']);
        $this->expectException(ValidationException::class);
        $this->manage('preview', $period);
    }
}
