<?php

namespace Tests\Feature;

use App\Payroll\FilingWorkbook;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AgencyPayrollTest extends TestCase
{
    use DatabaseTransactions;

    public function test_effective_salary_sources_never_fall_back_to_other_tables(): void
    {
        $url = '/api/v1/salary-schedule?date=';
        $this->getJson($url.'2025-12-31')->assertNotFound();
        $this->getJson($url.'2026-01-01')->assertOk()->assertJsonPath('source', 'national-2026')->assertJsonCount(33, 'rates')->assertJsonPath('rates.11.0', 3170500);
        $path = sys_get_temp_dir().'/'.bin2hex(random_bytes(10)).'.json';
        try {
            foreach (['lgu' => 2700000, 'agency' => 2950000] as $source => $amount) {
                $date = $source === 'lgu' ? '2026-07-01' : '2026-10-01';
                file_put_contents($path, json_encode([11 => [$amount, $amount + 50000]], JSON_THROW_ON_ERROR));
                $this->artisan('payroll:rule', ['employer_id' => $this->id, 'effective' => $date, 'overtime_bps' => 0, '--profile' => 'ph-government', '--frequency' => 'monthly', '--schedule' => $source, '--authority' => 'Demo approval', '--jo-cap-bps' => $source === 'lgu' ? '1500' : null, '--rates' => $path])->assertSuccessful();
                $this->getJson($url.$date)->assertOk()->assertJsonPath('source', $source)->assertJsonPath('rates.11.1', $amount + 50000);
                if ($source === 'lgu') {
                    $this->postJson('/api/v1/preview', $this->pay)->assertUnprocessable();
                    $this->pay['employees'][1]['contract']['premium_bps'] = 1500;
                }
                $this->postJson('/api/v1/preview', $this->pay)->assertOk()->assertJsonPath('slips.1.input.salary', $amount);
            }
            $this->pay['employees'][0]['grade'] = 12;
            $this->postJson('/api/v1/preview', $this->pay)->assertUnprocessable();
            $this->getJson($url.'2026-08-01')->assertJsonPath('source', 'lgu');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_two_cutoffs_collect_only_at_close_and_preserve_monthly_floor(): void
    {
        DB::table('regulations')->where('employer_id', $this->id)->update(['frequency' => 'semi-monthly']);
        $row = $this->pay['employees'][0];
        $row['scheduled_minutes'] = $row['minutes'] = 4800;
        $row['agency']['leave_credit_minutes'] = 0;
        unset($row['agency']['bonus']);
        $p = ['starts' => '2026-11-01', 'ends' => '2026-11-15', 'employees' => [$row]];
        unset($p['employees'][0]['monthly_bases']);
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        unset($p['employees'][0]['agency']['loans']);
        $p['digest'] = $this->postJson('/api/v1/preview', $p)->assertOk()->json('digest');
        $this->postJson('/api/v1/runs', $p)->assertCreated();
        $row['agency']['loans'] = [['reference' => 'A', 'due' => 3000000, 'balance' => 5000000]];
        $p = ['starts' => '2026-11-16', 'ends' => '2026-11-30', 'employees' => [$row]];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.net', 0);
    }

    public function test_government_close_excludes_contractors_and_uses_the_benefit_limit(): void
    {
        $p = $this->pay;
        $p['digest'] = $this->postJson('/api/v1/preview', $p)->assertOk()->json('digest');
        $this->postJson('/api/v1/runs', $p)->assertCreated();
        $p['starts'] = '2026-12-01';
        $p['ends'] = '2026-12-31';
        unset($p['employees'][0]['agency']['bonus'],$p['employees'][0]['agency']['loans']);
        $p['employees'][0]['annual'] = ['basic' => 0, 'taxable' => 0, 'withheld' => 0, 'benefits' => 8000000, 'thirteenth_paid' => 0];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.thirteenth', 0)
            ->assertJsonPath('slips.1.annual.earned', 6052772)->assertJsonPath('slips.1.annual.taxableBenefit', 2670500);
    }

    private array $pay;

    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = DB::table('employers')->insertGetId(['name' => 'Grade demo', 'currency' => 'PHP', 'token_hash' => hash('sha256', 'agency')]);
        $this->withToken('agency');
        $this->artisan('payroll:rule', ['employer_id' => $this->id, 'effective' => '2026-01-01', 'overtime_bps' => 0, '--profile' => 'ph-government', '--frequency' => 'monthly', '--schedule' => 'national-2026'])->assertSuccessful();
        $this->pay = json_decode(file_get_contents(public_path('agency-sample.json')), true);
    }

    public function test_mixed_run_and_separate_remittance_lists(): void
    {
        $p = $this->pay;
        $preview = $this->postJson('/api/v1/preview', $p)->assertOk();
        $indexed = collect($preview->json('slips'))->keyBy('input.employee');
        $this->assertSame(3170500, $indexed['G001']['input']['salary']);
        $this->assertSame(144114, $indexed['G001']['lines']['salary_loss']);
        $this->assertSame(3026386, $indexed['G001']['lines']['regular']);
        $this->assertSame(3170500, $indexed['G001']['lines']['year_end']);
        $this->assertSame(500000, $indexed['G001']['lines']['cash_gift']);
        $this->assertSame(850000, $indexed['G001']['loans'][0]['remaining']);
        $this->assertSame(1140000, $indexed['J001']['lines']['net']);
        $this->assertSame(950000, $indexed['C001']['lines']['net']);
        $this->assertArrayNotHasKey('gsis', $indexed['J001']['lines']);
        $p['digest'] = $preview->json('digest');
        $this->postJson('/api/v1/runs', $p)->assertCreated();
        $this->postJson('/api/v1/runs', $p)->assertOk();
        $book = app(FilingWorkbook::class)->posted($this->id, '2026-11');
        $this->assertSame(2, $book->getSheetByName('GSIS remittance')->getHighestDataRow());
        $this->assertSame(3, $book->getSheetByName('JO and COS')->getHighestDataRow());
        $this->assertSame(2, $book->getSheetByName('BIR 1604-C and 2316')->getHighestDataRow());
        $this->assertEquals(1500, $book->getSheetByName('GSIS loans')->getCell('G2')->getValue());
    }

    public function test_rejects_wrong_salary_missing_step_and_contract_misclassification(): void
    {
        foreach ([['salary' => 1], ['grade' => 33, 'step' => 3], ['step' => 0]] as $invalid) {
            $p = $this->pay;
            $p['employees'][0] = $invalid + $p['employees'][0];
            $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        }
        $p = $this->pay;
        $p['employees'][1]['contract']['premium_bps'] = 2001;
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $p = $this->pay;
        $p['employees'][2]['monthly_bases'] = $p['employees'][0]['monthly_bases'];
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
    }

    public function test_bonus_eligibility_once_and_shared_exemption(): void
    {
        $p = $this->pay;
        $p['starts'] = '2026-05-01';
        $p['ends'] = '2026-05-31';
        $p['employees'][0]['agency']['bonus'] = ['kind' => 'midyear', 'cutoff_salary' => 6000000, 'service_months' => 4, 'active' => true, 'satisfactory' => false];
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $p['employees'][0]['agency']['bonus']['satisfactory'] = true;
        $p['digest'] = $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.midyear', 6000000)->json('digest');
        $this->postJson('/api/v1/runs', $p)->assertCreated();
        $p['starts'] = '2026-06-01';
        $p['ends'] = '2026-06-30';
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $this->postJson('/api/v1/preview', $this->pay)->assertOk()->assertJsonPath('totals.benefit_exempt', 3000000);
    }

    public function test_prorated_cash_gift_and_loan_limits(): void
    {
        $p = $this->pay;
        $p['employees'] = [$p['employees'][0]];
        $p['employees'][0]['agency']['bonus']['service_months'] = 3;
        $p['employees'][0]['agency']['loans'] = [['reference' => 'A', 'due' => 70000, 'balance' => 20000], ['reference' => 'B', 'due' => 5000000, 'balance' => 6000000]];
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.year_end', 0)->assertJsonPath('totals.cash_gift', 200000)->assertJsonPath('slips.0.loans.0.paid', 20000)->assertJsonPath('totals.net', 500000);
        $p['employees'][0]['agency']['loans'][1]['reference'] = 'A';
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
    }
}
