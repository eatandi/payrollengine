<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PayrollTest extends TestCase
{
    use DatabaseTransactions;

    public function test_sample_for_new_employer(): void
    {
        $this->artisan('payroll:employer', ['name' => 'Sample', 'currency' => 'USD'])->assertSuccessful();
        $this->assertDatabaseHas('employers', ['name' => 'Sample', 'currency' => 'USD']);
        $data = json_decode(file_get_contents(public_path('sample.json')), true);
        $this->postJson('/api/v1/preview', $data)->assertOk()
            ->assertJsonPath('totals.gross', 311600)
            ->assertJsonPath('totals.net', 294100);
    }

    private array $payload = ['starts' => '2026-01-01', 'ends' => '2026-01-15', 'employees' => [['employee' => '001', 'hourly' => 101, 'minutes' => 30, 'overtime_minutes' => 60, 'allowance' => 50, 'deduction' => 10]]];

    private int $employer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('payroll_test', DB::connection()->getDatabaseName());
        foreach (['alpha', 'beta'] as $token) {
            $id = DB::table('employers')->insertGetId(['name' => $token, 'currency' => 'USD', 'token_hash' => hash('sha256', $token)]);
            if ($token === 'alpha') {
                $this->employer = $id;
            }
        }
        $this->rule('2026-01-01', 15000);
        $this->withToken('alpha');
    }

    private function rule($date, $bps)
    {
        $this->artisan('payroll:rule', ['employer_id' => $this->employer, 'effective' => $date, 'overtime_bps' => $bps])->assertSuccessful();
    }

    public function test_post_replay_and_isolation(): void
    {
        $data = $this->payload;
        $data['digest'] = $this->postJson('/api/v1/preview', $data)->assertOk()->assertJsonPath('totals.net', 243)->assertJsonPath('totals.regular', 51)->assertJsonPath('totals.overtime', 152)->json('digest');
        $this->assertDatabaseCount('payruns', 0);
        $id = $this->postJson('/api/v1/runs', $data)->assertCreated()->json('id');
        $this->postJson('/api/v1/runs', $data)->assertOk()->assertJsonPath('id', $id);
        $this->getJson('/api/v1/runs')->assertJsonPath('data.0.id', $id);
        $this->getJson("/api/v1/runs/$id")->assertJsonPath('slips.data.0.lines.net', 243);
        $url = "/api/v1/runs/$id/slips/001";
        $this->getJson($url)->assertJsonPath('lines.net', 243);
        $data['ends'] = '2026-01-20';
        $data['digest'] = $this->postJson('/api/v1/preview', $data)->json('digest');
        $this->postJson('/api/v1/runs', $data)->assertConflict();
        $this->assertDatabaseCount('payslips', 1);
        $this->withToken('beta')->getJson($url)->assertNotFound();
        $this->withToken('bad')->getJson('/api/v1/runs')->assertUnauthorized();
    }

    public function test_rule_changes_require_review(): void
    {
        $data = $this->payload;
        $data['starts'] = '2026-01-03';
        $data['digest'] = $this->postJson('/api/v1/preview', $data)->json('digest');
        $this->rule('2026-01-02', 20000);
        $this->postJson('/api/v1/runs', $data)->assertConflict();
        $this->postJson('/api/v1/preview', $data)->assertJsonPath('totals.overtime', 202);
        $this->postJson('/api/v1/preview', $this->payload)->assertUnprocessable();
    }

    public function test_invalid_rows(): void
    {
        foreach (['minutes' => -1, 'hourly' => 1.2, 'deduction' => 1000, 'extra' => 1] as $key => $value) {
            $data = $this->payload;
            $data['employees'][0][$key] = $value;
            $this->postJson('/api/v1/preview', $data)->assertUnprocessable();
        }
        $data = $this->payload;
        $data['employees'][] = $data['employees'][0];
        $this->postJson('/api/v1/preview', $data)->assertUnprocessable();
    }

    public function test_bulk_run(): void
    {
        $data = $this->payload;
        for ($i = 1; $i < 10000; $i++) {
            $data['employees'][] = ['employee' => "E$i"] + $data['employees'][0];
        }
        $data['digest'] = $this->postJson('/api/v1/preview', $data)->assertOk()->assertJsonPath('totals.net', 2430000)->json('digest');
        DB::enableQueryLog();
        $this->postJson('/api/v1/runs', $data)->assertCreated();
        $this->assertLessThan(35, count(DB::getQueryLog()));
        $this->assertDatabaseCount('payslips', 10000);
    }
}
