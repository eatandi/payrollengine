<?php

namespace App\Payroll;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class FilingWorkbook
{
    private const MONEY = '#,##0.00;[Red](#,##0.00);0.00';

    public function posted(int $id, string $month, array $directory = []): Spreadsheet
    {
        Validator::make(compact('month'), ['month' => 'required|date_format:Y-m'])->validate();
        $employer = DB::table('employers')->where('id', $id)->first();
        PayInput::check($employer && $employer->currency === 'PHP', 'Choose a PHP employer.');
        $from = substr($month, 0, 4).'-01-01';
        $end = (new \DateTimeImmutable($month.'-01'))->format('Y-m-t');
        $records = DB::table('payruns as r')->join('payslips as s', 's.run_id', '=', 'r.id')
            ->where('r.employer_id', $id)->whereBetween('r.ends', [$from, $end])
            ->selectRaw("r.id,r.ends,r.snapshot->'rule'->>'profile' as profile,s.employee,
 (SELECT a.id FROM payroll_adjustments a WHERE a.run_id=r.id AND a.employee=s.employee ORDER BY a.id DESC LIMIT 1) AS correction,
 COALESCE((SELECT a.corrected FROM payroll_adjustments a WHERE a.run_id=r.id AND a.employee=s.employee ORDER BY a.id DESC LIMIT 1),s.detail) AS slip")
            ->orderBy('r.ends')->orderBy('s.employee')->cursor();
        $profile = null;
        $ytd = $current = $corrections = $runs = [];
        $contracts = $loanRows = $agency = [];
        foreach ($records as $record) {
            $profile ??= $record->profile;
            PayInput::check(in_array($profile, ['ph-private', 'ph-government'], true) && $profile === $record->profile, 'Review manual or mixed payroll profiles separately.');
            $code = $record->employee;
            $slip = json_decode($record->slip, true, 512, JSON_THROW_ON_ERROR);
            $lines = $slip['lines'];
            PayInput::check(isset($lines['employer_total']), 'Historical slips lack employer amounts. Reconcile legacy periods first.');
            if ($record->correction) {
                $corrections[] = [$record->id, $code, (string) $record->correction, $record->ends];
            }
            $runs[$record->id] = [$record->id, $record->ends];
            $input = $slip['input'];
            $included = substr($record->ends, 0, 7) === $month;
            if (isset($input['contract'])) {
                if ($included) {
                    $contracts[] = [$code, $record->ends, strtoupper($input['contract']['type']), $directory['members'][$code]['tin'] ?? '', $lines['regular'], $lines['premium'], $lines['overtime'], $lines['gross'], $lines['contract_income_tax'], $lines['business_tax'], $lines['deduction'], $lines['retro'], $lines['net']];
                }

                continue;
            }
            if ($included && isset($input['agency'])) {
                $agency[] = [$code, $record->ends, (string) ($input['grade'] ?? ''), (string) ($input['step'] ?? ''), $input['salary'], (string) $input['agency']['leave_credit_minutes'], $input['agency']['salary_loss'], $lines['midyear'] ?? 0, $lines['year_end'] ?? 0, $lines['cash_gift'] ?? 0, $lines['benefit_exempt'] ?? 0];
                foreach ($slip['loans'] ?? [] as $loan) {
                    $loanRows[] = [$code, $record->ends, $directory['members'][$code]['gsis'] ?? '', $loan['reference'], $loan['balance'], $loan['due'], $loan['paid'], $loan['deferred'], $loan['remaining']];
                }
            }
            foreach ($lines as $key => $value) {
                $ytd[$code][$key] = ($ytd[$code][$key] ?? 0) + $value;
                if (substr($record->ends, 0, 7) === $month) {
                    $current[$code][$key] = ($current[$code][$key] ?? 0) + $value;
                }
            }
            if (isset($slip['annual'])) {
                $ytd[$code]['annual'] = $slip['annual'];
            }
            if (substr($record->ends, 0, 7) === $month && isset($slip['input']['monthly_bases'])) {
                PayInput::check(! isset($current[$code]['bases']), 'Duplicate monthly bases. Review before filing.');
                $current[$code]['bases'] = $slip['input']['monthly_bases'];
            }
        }
        PayInput::check((bool) $current || ! empty($contracts), 'No posted payroll for that month.');

        $book = $this->build($profile, $month, $employer->name, $current, $ytd, $directory, array_values($runs), $corrections);
        if ($profile === 'ph-government') {
            $this->sheet($book, 'Agency pay', ['Employee', 'Period end', 'Grade', 'Step', 'Monthly salary', 'Credit minutes', 'Leave loss', 'Midyear', 'Year end', 'Cash gift', 'Exempt benefits'], $agency);
            $this->sheet($book, 'GSIS loans', ['Employee', 'Period end', 'BP number', 'Reference', 'Opening', 'Billed', 'Collected', 'Deferred', 'Remaining'], $loanRows);
            $this->sheet($book, 'JO and COS', ['Worker', 'Period end', 'Contract', 'TIN', 'Service pay', 'Premium', 'Overtime', 'Gross', 'Income tax', 'Business tax', 'Other', 'Retro', 'Net'], $contracts);
        }

        return $book;
    }

    public function build(string $profile, string $month, string $name, array $current = [], array $ytd = [], array $directory = [], array $runs = [], array $corrections = []): Spreadsheet
    {
        $public = $profile === 'ph-government';
        $fund = $public ? 'gsis' : 'sss';
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        $controls = [
            ['Status', 'DRAFT • Reconcile with agency records before filing'],
            ['Employer', $name], ['Coverage', $month], ['Profile', $profile], ['Employer TIN / branch', $directory['tin'] ?? ''],
            ['Insurance employer ID', $directory[$fund] ?? ''], ['PhilHealth PEN', $directory['pen'] ?? ''], ['Pag-IBIG employer ID', $directory['hdmf'] ?? ''], ['Registered address', $directory['address'] ?? ''],
            ['Current employees', (string) count($current)], ['Corrections', (string) count($corrections)],
            ['Basis', 'Periods ending in the month. Latest corrections replace original amounts.'],
            ['BIR annual sheets', 'Posted year-to-date only. Verify prior employer and opening balances.'],
            ['Review', 'Check blank IDs, missing bases, exemptions and any prior returns.'],
            ['Submission', 'Transfer reviewed values into current approved forms. No submission made.']];
        $insurance = $health = $fundRows = $bir = $certs = $checks = [];
        $gross = $mandatory = $withheld = $benefits = $other = 0;
        ksort($current, SORT_STRING);
        foreach ($current as $code => $l) {
            $code = (string) $code;
            $person = $directory['members'][$code] ?? [];
            $base = $l['bases'] ?? [];
            $who = [$code, $person['last'] ?? '', $person['first'] ?? ''];
            foreach ([$fund, 'tin', 'pin', 'mid', 'last', 'first'] as $field) {
                if (empty($person[$field])) {
                    $checks[] = [$code, "Missing $field"];
                }
            }
            if (! $base) {
                $checks[] = [$code, 'No monthly contribution base'];
            }
            $insurance[] = [...$who, $person[$fund] ?? '', $base[$fund] ?? null, $l[$fund] ?? 0, $l['employer_'.$fund] ?? 0, $l['employer_ec'], $l['employer_ec'] + ($l[$fund] ?? 0) + ($l['employer_'.$fund] ?? 0)];
            $health[] = [...$who, $person['pin'] ?? '', $base['philhealth'] ?? null, $l['philhealth'], $l['employer_philhealth'], $l['philhealth'] + $l['employer_philhealth']];
            $fundRows[] = [$person['mid'] ?? '', '', 'F1', $who[1], $who[2], $person['extension'] ?? '', $person['middle'] ?? '', str_replace('-', '', $month), $l['pagibig'], $l['employer_pagibig'], $person['remarks'] ?? '', $code];
            $gross += $l['gross'];
            $mandatory += self::mandatory($l);
            $withheld += $l['withholding'];
            $other += ($l['exempt'] ?? 0) - ($l['benefit_exempt'] ?? 0);
            $benefits += ($l['thirteenth'] ?? 0) + ($l['midyear'] ?? 0) + ($l['year_end'] ?? 0) + ($l['cash_gift'] ?? 0);
        }
        $bir = [['14', 'Total compensation', $current ? $gross : null], ['Review', '13th month and bonuses before exemption', $current ? $benefits : null], ['19', 'Employee mandatory contributions', $current ? $mandatory : null], ['20', 'Other approved exemptions • classify before filing', $current ? $other : null], ['25', 'Taxes withheld including refunds', $current ? $withheld : null], ['17', 'Confirm exempt benefits against annual limit', null], ['26', 'Review adjustments from earlier periods', null]];
        foreach ($ytd as $code => $l) {
            $annual = $l['annual'] ?? null;
            $person = $directory['members'][$code] ?? [];
            $certs[] = [(string) $code, $person['tin'] ?? '', $person['last'] ?? '', $person['first'] ?? '', $l['gross'], self::mandatory($l), $l['thirteenth'] ?? 0, $l['exempt'] ?? 0, $l['withholding'], $annual['income'] ?? null, $annual['tax'] ?? null, $annual ? 'Closed' : 'Pending'];
            if (! $annual && substr($month, 5) === '12') {
                $checks[] = [(string) $code, 'Annual close missing'];
            }
        }
        $this->sheet($book, 'Review', ['Field', 'Value'], $controls);
        $this->sheet($book, 'Exceptions', ['Employee', 'Review required'], $checks);
        $this->sheet($book, $public ? 'GSIS remittance' : 'SSS collection', ['Employee', 'Last name', 'First name', $public ? 'BP number' : 'SS number', 'Compensation base', 'Employee', 'Employer', 'EC', 'Total'], $insurance);
        $this->sheet($book, 'PhilHealth EPRS', ['Employee', 'Last name', 'First name', 'PIN', 'Monthly basic', 'Employee', 'Employer', 'Total'], $health);
        $this->sheet($book, 'Pag-IBIG MCRF', ['MID or RTN', 'Account', 'Program', 'Last name', 'First name', 'Extension', 'Middle name', 'Percov', 'EE share', 'ER share', 'Remarks', 'Employee'], $fundRows);
        $this->sheet($book, 'BIR 1601-C', ['Item', 'Worksheet amounts • confirm classification', 'Amount'], $bir);
        $this->sheet($book, 'BIR 1604-C and 2316', ['Employee', 'TIN', 'Last name', 'First name', 'Gross YTD', 'EE mandatory', '13th paid', 'Other exempt', 'Tax withheld', 'Annual taxable', 'Annual tax', 'Close'], $certs);
        $this->sheet($book, 'Source periods', ['Run ID', 'Period end'], $runs);
        $this->sheet($book, 'Corrections', ['Run ID', 'Employee', 'Latest revision', 'Period end'], $corrections);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private static function mandatory(array $l): int
    {
        return ($l['gsis'] ?? 0) + ($l['sss'] ?? 0) + $l['philhealth'] + $l['pagibig'];
    }

    private function sheet(Spreadsheet $book, string $name, array $headers, array $rows): void
    {
        $ws = $book->createSheet()->setTitle($name);
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $ws->fromArray($headers, null, 'A1');
        $ws->freezePane('B2')->setShowGridlines(false);
        $ws->getRowDimension(1)->setRowHeight(28);
        $ws->getStyle("A1:{$last}1")->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '13495B']], 'alignment' => ['vertical' => 'center']]);
        $ws->getSheetView()->setZoomScale(90);
        foreach ($headers as $i => $header) {
            $ws->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth(max(18, strlen($header) + 4));
        }
        if ($name === 'Review') {
            $ws->getColumnDimension('A')->setWidth(30);
            $ws->getColumnDimension('B')->setWidth(85);
        }
        if (in_array($name, ['Corrections', 'Source periods'])) {
            $ws->getColumnDimension('A')->setWidth(42);
        }
        if ($name === 'Exceptions') {
            $ws->getColumnDimension('B')->setWidth(48);
        }
        foreach ($rows as $i => $row) {
            $n = $i + 2;
            if ($n % 2 === 0) {
                $ws->getStyle("A$n:$last$n")->getFill()->setFillType('solid')->getStartColor()->setRGB('EAF4F3');
            }
            foreach ($row as $j => $v) {
                if ($v === null) {
                    continue;
                }
                $cell = $ws->getCell([$j + 1, $n]);
                if (is_int($v)) {
                    $cell->setValueExplicit(bcdiv((string) $v, '100', 2), DataType::TYPE_NUMERIC);
                    $cell->getStyle()->getNumberFormat()->setFormatCode(self::MONEY);
                } else {
                    PayInput::check(is_string($v), 'Use strings for names and identifiers.');
                    $cell->setValueExplicit($v, DataType::TYPE_STRING);
                }
            }
        }
        if ($rows && $name !== 'Review') {
            $ws->setAutoFilter('A1:'.$last.(count($rows) + 1));
        }
    }

    public function save(Spreadsheet $book, string $file): void
    {
        $stream = fopen($file, 'xb');
        try {
            (new Xlsx($book))->setPreCalculateFormulas(false)->save($stream);
        } finally {
            fclose($stream);
            $book->disconnectWorksheets();
        }
    }
}
