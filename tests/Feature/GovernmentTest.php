<?php

namespace Tests\Feature;

use App\Payroll\AgencyTemplate;
use App\Payroll\Annual;
use App\Payroll\FilingWorkbook;
use App\Payroll\Reconciliation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

final class GovernmentTest extends TestCase
{
    use DatabaseTransactions;

    public function test_mapping_keeps_formula_and_preserves_ids(): void
    {
        $service = new FilingWorkbook;
        $file = sys_get_temp_dir().'/'.bin2hex(random_bytes(12)).'.xlsx';
        $template = new Spreadsheet;
        $template->getActiveSheet()->setTitle('Remittance')->setCellValue('H8', '=SUM(E8:G8)');
        $service->save($template, $file);
        try {
            $p = $this->input;
            $p['digest'] = $this->postJson('/api/v1/preview', $p)->json('digest');
            $this->postJson('/api/v1/runs', $p)->assertCreated();
            $book = $service->posted($this->id, '2026-11', ['members' => ['G001' => ['last' => 'Demo', 'first' => 'Employee', 'gsis' => '0012345678']]]);
            $map = json_decode(file_get_contents(base_path('examples/filings/mapping.json')), true);
            $map['sha256'] = hash_file('sha256', $file);
            $mapper = new AgencyTemplate;
            $dest = $mapper->fill($book, $file, $map)->getActiveSheet();
            $this->assertSame('0012345678', $dest->getCell('A8')->getValue());
            $this->assertEquals(2700, $dest->getCell('E8')->getValue());
            $this->assertSame('=SUM(E8:G8)', $dest->getCell('H8')->getValue());
            $map['blocks'][0]['columns']['D'] = 'H';
            $this->expectException(ValidationException::class);
            $mapper->fill($book, $file, $map);
        } finally {
            unlink($file);
        }
    }

    private int $id;

    private array $input;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = DB::table('employers')->insertGetId(['name' => 'Agency', 'currency' => 'PHP', 'token_hash' => hash('sha256', 'gov')]);
        $this->withToken('gov');
        $this->artisan('payroll:rule', ['employer_id' => $this->id, 'effective' => '2026-01-01', 'overtime_bps' => 0, '--profile' => 'ph-government', '--frequency' => 'monthly'])->assertSuccessful();
        $this->input = json_decode(file_get_contents(public_path('ph-government.json')), true);
    }

    public function test_agency_credits_and_annual_close(): void
    {
        $p = $this->input;
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.gsis', 270000)->assertJsonPath('totals.sss', 0)->assertJsonPath('totals.employer_gsis', 360000)->assertJsonPath('totals.employer_total', 465000)->assertJsonPath('totals.withholding', 82755)->assertJsonPath('totals.net', 2752245);
        $p['employees'][0]['agency']['leave_credit_minutes'] = 0;
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $p['employees'][0]['agency']['salary_loss'] = 10000;
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.regular', 2990000);
        $p['employees'][0]['agency']['coverage'] = 'jo';
        $this->postJson('/api/v1/preview', $p)->assertUnprocessable();
        $p = $this->input;
        $p['digest'] = $this->postJson('/api/v1/preview', $p)->json('digest');
        $this->postJson('/api/v1/runs', $p)->assertCreated();
        $p = $this->input;
        $p['starts'] = '2026-12-01';
        $p['ends'] = '2026-12-31';
        $p['employees'][0]['annual'] = array_fill_keys(Annual::OPENING, 0);
        $this->postJson('/api/v1/preview', $p)->assertOk()->assertJsonPath('totals.thirteenth', 0)->assertJsonPath('slips.0.annual.income', 5270000);
    }

    public function test_worksheet_round_trip_and_isolation(): void
    {
        $p = $this->input;
        $p['digest'] = $this->postJson('/api/v1/preview', $p)->json('digest');
        $this->postJson('/api/v1/runs', $p)->assertCreated();
        $service = new FilingWorkbook;
        $book = $service->posted($this->id, '2026-11', ['members' => ['G001' => ['last' => '=1+2', 'gsis' => '0012345678']]]);
        $file = sys_get_temp_dir().'/'.bin2hex(random_bytes(12)).'.xlsx';
        $service->save($book, $file);
        try {
            $copy = IOFactory::load($file);
            $gsis = $copy->getSheetByName('GSIS remittance');
            $this->assertSame('0012345678', $gsis->getCell('D2')->getValue());
            $this->assertSame('s', $gsis->getCell('B2')->getDataType());
            $this->assertEquals(6400, $gsis->getCell('I2')->getValue());
            $this->assertNull($copy->getSheetByName('SSS collection'));
            $this->assertEquals(827.55, $copy->getSheetByName('BIR 1601-C')->getCell('C6')->getValue());
        } finally {
            unlink($file);
        }
        $this->getJson('/api/v1/filings/2026-11')->assertOk()->assertDownload('draft-2026-11.xlsx');
        DB::table('employers')->insert(['name' => 'Different', 'currency' => 'PHP', 'token_hash' => hash('sha256', 'other')]);
        $this->withToken('other')->getJson('/api/v1/filings/2026-11')->assertUnprocessable();
    }

    public function test_reconcile_never_posts(): void
    {
        $e = DB::table('employers')->where('id', $this->id)->first();
        $approved = ['starts' => $this->input['starts'], 'ends' => $this->input['ends'], 'profile' => 'ph-government', 'frequency' => 'monthly', 'effective' => '2026-01-01', 'overtime_bps' => 0, 'employer_id' => $this->id, 'employees' => [['employee' => 'G001', 'regular' => 3000000, 'overtime' => 0, 'gross' => 3200000, 'deduction' => 0, 'gsis' => 270000, 'philhealth' => 75000, 'pagibig' => 20000, 'withholding' => 82755, 'net' => 2752245, 'employer_total' => 465000, 'minutes' => 9570, 'overtime_minutes' => 0]]];
        $service = new Reconciliation;
        $this->assertTrue($service->compare($e, $this->input, $approved)['matched']);
        $approved['employees'][0]['net']++;
        $this->assertSame('net',$service->compare($e,$this->input,$approved)['differences'][0]['field']);
        $this->assertDatabaseCount('payruns',0);
    }
}
