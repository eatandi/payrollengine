<?php

namespace Tests\Feature;

use App\Payroll\Formulas;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PayCycleTest extends TestCase
{
    use DatabaseTransactions;

    public function test_demo_files_and_annual_register(): void
    {
        $this->setupRule('monthly');
        $this->get('/employee')->assertOk()->assertSee('My payslips');
        $this->postRun(json_decode(file_get_contents(base_path('examples/13th-month.json')), true));
        $data = json_decode(file_get_contents(public_path('ph-december.json')), true);
        $this->postJson('/api/v1/preview', $data)->assertOk()
            ->assertJsonPath('totals.thirteenth', 0)
            ->assertJsonPath('totals.withholding', 100695)
            ->assertJsonPath('totals.net', 2654305);
        $id = $this->postRun($data);
        $csv = $this->get("/api/v1/runs/$id/register")->assertOk()->streamedContent();
        $this->assertStringContainsString('360000.00,30000.00,30000.00,0.00,330600.00,12090.00,11083.05,1006.95', $csv);
    }

    public function test_supplemental_payment_counts_once_at_year_close(): void
    {
        $p = $this->setupRule('monthly');
        $this->postRun($p);
        $bonus = ['kind' => 'thirteenth', 'starts' => '2026-12-20', 'ends' => '2026-12-20', 'employees' => [['employee' => 'E001', 'opening_basic' => 0, 'remaining_basic' => 3000000, 'external_paid' => 0]]];
        $this->postJson('/api/v1/preview', $bonus)->assertOk()->assertJsonPath('totals.thirteenth', 500000);
        $this->postRun($bonus);
        $this->postJson('/api/v1/preview', $bonus)->assertConflict();
        $p['starts'] = '2026-12-01';
        $p['ends'] = '2026-12-31';
        $p['employees'][0]['annual'] = ['basic' => 0, 'taxable' => 0, 'withheld' => 0, 'benefits' => 0, 'thirteenth_paid' => 0];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.thirteenth', 0)->assertJsonPath('slips.0.annual.paid', 500000);
        $this->postRun($p);
    }

    public function test_december_reconciles_advances_and_refunds(): void
    {
        $p = $this->setupRule('monthly');
        $p['employees'][0]['thirteenth_advance'] = 200000;
        $this->postRun($p);
        unset($p['employees'][0]['thirteenth_advance']);
        $p['starts'] = '2026-12-01';
        $p['ends'] = '2026-12-31';
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $p['employees'][0]['annual'] = ['basic' => 0, 'taxable' => 0, 'withheld' => 0, 'benefits' => 0, 'thirteenth_paid' => 0];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('slips.0.annual.income', 5510000)
            ->assertJsonPath('totals.withholding', -100755)->assertJsonPath('totals.thirteenth', 300000)
            ->assertJsonPath('totals.net', 3155755);
        $p['employees'][0]['annual'] = ['basic' => 30000000, 'taxable' => 30000000, 'withheld' => 1500000, 'benefits' => 8000000, 'thirteenth_paid' => 0];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('slips.0.annual.taxableBenefit', 2000000)
            ->assertJsonPath('slips.0.annual.income', 37510000)->assertJsonPath('totals.withholding', 275745);
        $this->postRun($p);
    }

    public function test_stacked_premiums_and_employer_contributions(): void
    {
        $p = $this->setupRule('monthly');
        $row = &$p['employees'][0];
        unset($row['salary'],$row['scheduled_minutes']);
        $row['hourly'] = 10000;
        $row['overtime_minutes'] = 60;
        $row['premiums'] = [['type' => 'regular_holiday', 'minutes' => 480, 'overtime_minutes' => 60, 'night_minutes' => 120, 'night_overtime_minutes' => 60]];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.premium', 80000)
            ->assertJsonPath('totals.night', 6600)->assertJsonPath('totals.overtime', 26000)
            ->assertJsonPath('totals.employer_total', 398000)->assertJsonPath('totals.net', 1467600);
        $row['premiums'][0]['night_minutes'] = 481;
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
    }

    public function test_effective_script_and_rejection_of_unknown_operations(): void
    {
        $p = $this->setupRule('monthly');
        $this->artisan('payroll:rule', ['employer_id' => DB::table('employers')->where('name', 'Pay')->value('id'), 'effective' => '2026-02-01', 'overtime_bps' => 12500, '--profile' => 'ph-private', '--frequency' => 'monthly', '--script' => base_path('examples/attendance-bonus.json')])->assertSuccessful();
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('slips.0.awards.attendance_bonus', 50000);
        $this->expectException(ValidationException::class);
        Formulas::run([['code' => 'bad', 'expression' => ['unknown', 1, 2]]], []);
    }

    public function test_employee_credentials_are_scoped_expiring_and_revocable(): void
    {
        $p = $this->setupRule('monthly');
        $p['employees'][] = ['employee' => 'E002'] + $p['employees'][0];
        $this->postRun($p);
        $id = DB::table('employers')->where('name', 'Pay')->value('id');
        $other = DB::table('employers')->insertGetId(['name' => 'Other', 'currency' => 'PHP', 'token_hash' => hash('sha256', 'other')]);
        $this->withToken('other');
        $this->artisan('payroll:rule', ['employer_id' => $other, 'effective' => '2026-01-01', 'overtime_bps' => 12500, '--profile' => 'ph-private', '--frequency' => 'monthly'])->assertSuccessful();
        $this->postRun($p);
        $url = '/api/v1/me/slips';
        $this->getJson($url)->assertUnauthorized();
        $this->artisan('payroll:access', ['employer' => $id, 'employee' => 'E001'])->assertSuccessful();
        DB::table('employee_access')->where('employer_id', $id)->update(['token_hash' => hash('sha256', 'personal')]);
        $this->withToken('personal')->getJson($url.'?employee=E002')->assertOk()->assertJsonCount(1, 'slips')->assertJsonPath('employee', 'E001')->assertJsonPath('employer', 'Pay');
        $this->getJson('/api/v1/runs')->assertUnauthorized();
        $this->travel(31)->days();
        $this->getJson($url)->assertUnauthorized();
        $this->travelBack();
        $this->artisan('payroll:access', ['employer' => $id, 'employee' => 'E001', '--revoke' => true])->assertSuccessful();
        $this->getJson($url)->assertUnauthorized();
    }

    private function setupRule(string $frequency): array
    {
        $id = DB::table('employers')->insertGetId(['name' => 'Pay', 'currency' => 'PHP', 'token_hash' => hash('sha256', 'pay')]);
        $this->withToken('pay');
        $this->artisan('payroll:rule', ['employer_id' => $id, 'effective' => '2026-01-01', 'overtime_bps' => 12500, '--frequency' => $frequency, '--profile' => 'ph-private'])->assertSuccessful();

        return json_decode(file_get_contents(public_path('ph-monthly.json')), true);
    }

    private function postRun(array $data): string
    {
        $data['digest'] = $this->postJson('/api/v1/preview', $data)->assertOk()->json('digest');
        $id = $this->postJson('/api/v1/runs', $data)->assertCreated()->json('id');
        $this->postJson('/api/v1/runs', $data)->assertOk()->assertJsonPath('id', $id);

        return $id;
    }

    public function test_monthly_contributions_and_tax(): void
    {
        $p = $this->setupRule('monthly');
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.sss', 150000)->assertJsonPath('totals.philhealth', 75000)->assertJsonPath('totals.pagibig', 20000)->assertJsonPath('totals.withholding', 100755)->assertJsonPath('totals.net', 2654245);
        $p['employees'][0]['monthly_bases'] = ['sss' => 3475000, 'philhealth' => 20000000, 'pagibig' => 150000];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.sss', 175000)->assertJsonPath('totals.philhealth', 250000)->assertJsonPath('totals.pagibig', 1500);
        unset($p['employees'][0]['monthly_bases']);
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
    }

    public function test_two_full_halves_reconcile_an_odd_cent(): void
    {
        $p = $this->setupRule('semi-monthly');
        $p['employees'][0]['salary'] = 3000001;
        $p['starts'] = '2026-02-16';
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.regular', 1500000);
        $p['starts'] = '2026-02-01';
        $p['ends'] = '2026-02-15';
        unset($p['employees'][0]['monthly_bases']);
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.regular', 1500001);
    }

    public function test_semi_monthly_attendance(): void
    {
        $p = $this->setupRule('semi-monthly');
        $p['ends'] = '2026-02-15';
        $r = &$p['employees'][0];
        unset($r['minutes'],$r['overtime_minutes'],$r['monthly_bases']);
        $r['scheduled_minutes'] = 1920;
        foreach (['complete', 'absent', 'paid_leave', 'complete'] as $i => $state) {
            $r['attendance'][] = ['work_date' => '2026-02-0'.($i + 1), 'scheduled_min' => 480, 'state' => $state, 'combined_min' => $i === 0 ? 30 : 0, 'approved_ot_min' => $i === 0 ? 60 : 0];
        }
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.regular', 1101563)->assertJsonPath('totals.overtime', 58594)->assertJsonPath('totals.sss', 0)->assertJsonPath('totals.withholding', 17769);
        $r['attendance'][0]['state'] = 'incomplete';
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $r['attendance'][0] = $r['attendance'][1];
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
    }

    public function test_biweekly_salary_and_month_close(): void
    {
        $p = $this->setupRule('biweekly');
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $p['employees'][0]['salary'] = 5200000;
        $p['starts'] = '2026-02-15';
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.regular', 2400000)->assertJsonPath('totals.sss', 150000);
        $p['starts'] = '2026-02-01';
        $p['ends'] = '2026-02-14';
        unset($p['employees'][0]['monthly_bases']);
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.sss', 0)->assertJsonPath('totals.withholding', 258840);
    }

    public function test_cross_employer_access_and_register(): void
    {
        $p = $this->setupRule('monthly');
        $id = $this->postRun($p);
        $url = "/api/v1/runs/$id/register";
        $csv = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('E001,2026-02-01,2026-02-28,PHP,30000.00,0.00,0.00,30000.00,1500.00,750.00,200.00,1007.55,0.00,0.00,26542.45', $csv);
        DB::table('employers')->insert(['name' => 'Other', 'currency' => 'PHP', 'token_hash' => hash('sha256', 'other')]);
        $this->withToken('other')->get($url)->assertNotFound();
        $this->postJson('/api/v1/adjustments', ['run_id' => $id, 'reason' => 'Correction', 'replacement' => $p['employees'][0]])->assertNotFound();
    }

    public function test_semi_monthly_close_with_hourly_attendance(): void
    {
        $p = $this->setupRule('semi-monthly');
        $p['starts'] = '2026-02-16';
        $p['employees'][0] = ['employee' => 'E001', 'hourly' => 20000, 'attendance' => [
            ['work_date' => '2026-02-16', 'state' => 'complete', 'scheduled_min' => 480, 'combined_min' => 15, 'approved_ot_min' => 60],
            ['work_date' => '2026-02-17', 'state' => 'complete', 'scheduled_min' => 480, 'combined_min' => 0, 'approved_ot_min' => 0],
        ], 'monthly_bases' => $p['employees'][0]['monthly_bases'], 'allowance' => 0, 'deduction' => 0];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.regular', 315000)->assertJsonPath('totals.overtime', 25000)->assertJsonPath('totals.statutory', 245000);
    }

    public function test_retro_settles_once_and_recalculates_tax(): void
    {
        $p = $this->setupRule('monthly');
        $id = $this->postRun($p);
        $change = ['run_id' => $id, 'replacement' => $p['employees'][0], 'reason' => 'Approved allowance'];
        $change['replacement']['allowance'] = 10000;
        $url = '/api/v1/adjustments';
        $change['digest'] = $this->postJson($url, $change)->assertOk()->assertJsonPath('delta.net', 8500)->json('digest');
        $this->postJson($url, $change)->assertCreated();
        $this->postJson($url, $change)->assertOk();
        $this->getJson($url.'?pending=1')->assertJsonCount(1, 'data');
        unset($change['digest']);
        $change['replacement']['allowance'] = 5000;
        $change['digest'] = $this->postJson($url, $change)->assertOk()->assertJsonPath('delta.net', -4250)->json('digest');
        $this->postJson($url, $change)->assertCreated();
        $this->getJson("/api/v1/runs/$id/slips/E001")->assertJsonPath('lines.allowance', 0);
        $p['starts'] = '2026-03-01';
        $p['ends'] = '2026-03-31';
        $this->postJson('/api/v1/preview', $p)->assertJsonPath('totals.retro', 4250);
        $this->postRun($p);
        $this->getJson($url.'?pending=1')->assertJsonCount(0, 'data');
        $p['starts'] = '2026-04-01';
        $p['ends'] = '2026-04-30';
        $this->postJson('/api/v1/preview', $p)->assertJsonPath('totals.retro', 0);
    }
}
