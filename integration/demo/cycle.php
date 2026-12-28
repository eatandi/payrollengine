<?php

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

if (PHP_SAPI !== 'cli' || ! getenv('LOCALAPPDATA')) {
    exit;
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
ini_set('zend.exception_ignore_args', '1');

function verify(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

final class DemoSession
{
    private Client $http;

    private string $csrf;

    public function __construct(array $login)
    {
        $this->http = new Client(['base_uri' => 'http://127.0.0.1:8000', 'cookies' => new CookieJar, 'allow_redirects' => false, 'http_errors' => false, 'timeout' => 125, 'proxy' => '']);
        $form = $this->http->get('/sign-in');
        verify(preg_match('/name="_token"[^>]*value="([^"]+)"/', (string) $form->getBody(), $match) === 1, 'Sign-in form missing.');
        $result = $this->http->post('/sign-in', ['form_params' => ['_token' => $match[1], 'email' => $login['email'], 'password' => $login['password']]]);
        verify($result->getStatusCode() === 302, 'Sign-in rejected.');
        $page = $this->http->get('/payroll');
        $html = (string) $page->getBody();
        verify($page->getStatusCode() === 200 && str_contains($html, 'Municipality of Luntian | PAYROLL DEMO') && preg_match('/id="pr"[^>]*data-token="([^"]+)"/', $html, $match) === 1, 'Expected the Luntian demo payroll page.');
        $this->csrf = $match[1];
        $loaded = $this->call('load');
        verify($loaded['actor'] === $login['id'] && count($loaded['people']) === 6, 'Wrong demo actor or roster.');
    }

    public function call(string $action, array $params = [], int $expected = 200, ?string $filename = null): array
    {
        $response = $this->http->post('/payroll/'.$action, ['headers' => ['Accept' => 'application/json', 'X-CSRF-TOKEN' => $this->csrf], 'json' => $params]);
        $body = (string) $response->getBody();
        $code = $response->getStatusCode();
        verify($code === $expected, "$action returned $code instead of $expected. ".($code === 422 || $code === 409 ? (json_decode($body, true)['message'] ?? '') : ''));
        if ($filename !== null) {
            verify(file_put_contents($filename, $body) === strlen($body) && strlen($body) > 100, "Failed download $action");

            return [];
        }

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function lock(): void
    {
        $response = $this->http->post('/dtr/lock', ['form_params' => ['_token' => $this->csrf, 'month' => '2026-10']]);
        verify($response->getStatusCode() === 302, 'Month lock failed.');
    }
}

$dir = getenv('LOCALAPPDATA').'/BMS-Payroll-Demo';
$officers = json_decode(file_get_contents("$dir/officers.json"), true, 512, JSON_THROW_ON_ERROR)['officers'];
$out = "$dir/October-2026";
if (! is_dir($out)) {
    mkdir($out, 0700);
}
$maker = new DemoSession($officers['preparer']);
$state = $maker->call('load');
$period = ['starts' => '2026-10-01', 'ends' => '2026-10-31'];
$month = ['month' => '2026-10'];
$people = array_column($state['people'], null, 'employee_no');
verify(array_keys($people) === ['LT-001', 'LT-002', 'LT-003', 'LT-004', 'LT-005', 'LT-006'], 'Unexpected roster.');
$period['options'] = [
    $people['LT-002']['id'] => ['leave' => 30],
    $people['LT-003']['id'] => ['days' => ['2026-10-13' => ['treatment' => 'paid_leave']]],
    $people['LT-004']['id'] => ['days' => ['2026-10-15' => ['ot' => 60]], 'otPay' => 50000],
    $people['LT-006']['id'] => ['units' => 4],
];
if (! $state['schedules']) {
    $maker->call('schedule', ['source' => 'lgu', 'frequency' => 'monthly', 'authority' => 'SYNTHETIC Luntian training schedule 2026', 'effective' => '2026-01-01', 'rates' => [8 => [2200000], 11 => [3300000], 15 => [4400000]], 'cap' => 2000]);
}
if (empty($state['directory'][0])) {
    $maker->call('directory', ['employee' => 0, 'revision' => 0, 'tin' => 'DEMO-TIN-0001', 'gsis' => 'DEMO-BP-0001', 'pen' => 'DEMO-PEN-0001', 'hdmf' => 'DEMO-MID-0001', 'address' => 'Training Hall, Luntian (simulation only)']);
}
$accounts = [];
foreach (array_values($people) as $i => $p) {
    $id = $p['id'];
    $code = $p['employee_no'];
    $accounts[$code] = '000000000'.($i + 1);
    if (empty($state['directory'][$id])) {
        $maker->call('directory', ['employee' => $id, 'revision' => 0, 'tin' => "TIN-$code", 'gsis' => "BP-$code", 'pin' => "PIN-$code", 'mid' => "MID-$code", 'holder' => 'DEMO '.$p['first_name'].' '.$p['last_name'], 'bank' => 'LANDBANK', 'account' => $accounts[$code]]);
    }
    if ($p['revision'] === 0) {
        $profile = ['id' => $id, 'revision' => 0, 'day' => 480, 'deductions' => $i === 0 ? [['name' => 'Training cooperative', 'when' => 'close', 'amount' => 25000]] : []];
        $profile += $i < 4 ? ['grade' => [8, 11, 15, 8][$i], 'step' => 1, 'allowance' => $i === 0 ? 100000 : 0, 'exempt' => $i === 0 ? 100000 : 0, 'loans' => $i === 0 ? [['reference' => 'DEMO-LOAN', 'balance' => 1200000, 'due' => 120000]] : []] :
        ['basis' => $i === 4 ? 'daily' : 'output', 'rate' => $i === 4 ? 85000 : 500000, 'premium' => $i === 4 ? 1000 : 0, 'income' => $i === 4 ? 200 : 500, 'business' => 300];
        $maker->call('profile', $profile);
    }
}
if (! $state['policy']) {
    $template = new Spreadsheet;
    $sheet = $template->getActiveSheet()->setTitle('Simulation');
    $sheet->mergeCells('A1:D1')->setCellValue('A1', 'DEMO ONLY | Fictitious account numbers | DO NOT UPLOAD');
    $sheet->fromArray(['Employee', 'Account', 'Holder', 'PHP credit'], null, 'A2');
    $sheet->getStyle('A1:D2')->getFont()->setBold(true);
    $sheet->getStyle('A1')->getFont()->getColor()->setRGB('AB1234');
    foreach (['A' => 18, 'B' => 22, 'C' => 32, 'D' => 20] as $column => $width) {
        $sheet->getColumnDimension($column)->setWidth($width);
    }
    $sheet->getStyle('D3:D8')->getNumberFormat()->setFormatCode('#,##0.00');
    (new Xlsx($template))->save("$dir/training-template.xlsx");
    $maker->call('policy', ['revision' => 0, 'reviewer' => $officers['reviewer']['id'], 'approver' => $officers['approver']['id'], 'finance' => $officers['finance']['id'], 'file' => base64_encode(file_get_contents("$dir/training-template.xlsx")), 'sheet' => 'Simulation', 'start' => 3, 'last' => 8, 'code' => 'A', 'account' => 'B', 'holder' => 'C', 'amount' => 'D']);
}
$checks = $maker->call('attendance', $period);
verify(count($checks) === 6, 'Missing DTR.');
foreach ($checks as $row) {
    verify(! $row['missing'] && ! $row['unresolved'] && ! $row['flags'], 'Resolve attendance blockers.');
}
if (! array_filter(array_column($checks, 'locked'))) {
    $error = $maker->call('preview', $period, 422);
    verify(str_contains($error['message'], 'unlocked'), 'Expected an unlocked attendance error.');
    echo "Unlocked preview refused.\n";
    $maker->lock();
}
$checks = $maker->call('attendance', $period);
verify(count(array_filter(array_column($checks, 'locked'))) === 6, 'Lock incomplete.');
echo "All 6 employees locked.\n";
$state = $maker->call('load');
if (! $state['runs']) {
    $preview = $maker->call('preview', $period);
    echo json_encode($preview['totals']).PHP_EOL;
    foreach ($preview['slips'] as $slip) {
        echo $slip['input']['employee'].' '.$slip['input']['minutes'].' min, '.$slip['lines']['net'].' centavos'.PHP_EOL;
    }
}

// Independent expected values for the synthetic October schedule, in centavos.
$net = ['LT-001' => 1882000, 'LT-002' => 2650420, 'LT-003' => 3578360, 'LT-004' => 1977000, 'LT-005' => 1954150, 'LT-006' => 1840000];
$totals = ['gross' => 16157000, 'net' => 13881930, 'statutory' => 2130070, 'withholding' => 395720, 'employer_total' => 1874500, 'deduction' => 25000, 'gsis_loan' => 120000, 'salary_loss' => 150000, 'overtime' => 50000];
$validate = function (array $result) use ($net, $totals) {
    foreach ($totals as $field => $amount) {
        verify($result['totals'][$field] === $amount, "Incorrect $field");
    }
    $actual = [];
    foreach ($result['slips'] as $slip) {
        $actual[$slip['input']['employee']] = $slip['lines']['net'];
    }
    ksort($actual);
    verify($actual === $net, 'Employee net pay discrepancy.');
};
$reviewer = new DemoSession($officers['reviewer']);
$approver = new DemoSession($officers['approver']);
$finance = new DemoSession($officers['finance']);
echo "All four demo officers signed in separately.\n";
$task = $state['queue'][0] ?? null;
if (! $state['runs']) {
    $validate($preview);
    $submission = $period + ['fingerprint' => $preview['fingerprint']];
    if (! $task) {
        $approver->call('submit', $submission, 403);
        $first = $maker->call('submit', $submission);
        $maker->call('approve', $first, 403);
        $approver->call('approve', $first, 403);
        $finance->call('bank', $first, 409);
        $reviewer->call('return', $first + ['note' => 'DEMO — verify the paid leave entry and approved overtime before resubmission.']);
        $returned = $maker->call('inspect', $first);
        verify($returned['draft']['options'] === $period['options'], 'Returned inputs not preserved.');
        verify($maker->call('load')['runs'] === [], 'Premature posting.');
        echo "Early approval and finance release blocked. Return preserved the draft.\n";
    }
    if (! $task || $task['state'] === 'returned') {
        $maker->call('submit', $submission);
        $task = $maker->call('load')['queue'][0];
    }
    $key = ['id' => $task['id']];
    if ($task['state'] === 'review') {
        $validate($reviewer->call('inspect', $key)['preview']);
        $reviewer->call('review', $key);
    }
    $reviewer->call('approve', $key, 403);
    $validate($approver->call('inspect', $key)['preview']);
    $posted = $approver->call('approve', $key);
    verify($posted === $approver->call('approve', $key), 'Retry created a different run.');
    echo "Approved and posted. Repeat approval returned the same run.\n";
}
$state = $maker->call('load');
verify(count($state['runs']) === 1 && $state['people'][0]['profile']['loans'][0]['balance'] === 1080000, 'Unexpected payroll count or loan balance.');
$task = $state['queue'][0];
$key = ['id' => $task['id']];
$run = ['run' => $task['run_id']];
verify($task['run_id'] === $state['runs'][0]['id'], 'Request is not linked to the posted run.');
$validate($maker->call('history', $run));
$maker->call('register', $run, 200, "$out/Register.csv");
$f = fopen("$out/Register.csv", 'r');
$header = fgetcsv($f, escape: '');
$register = [];
while ($cells = fgetcsv($f, escape: '')) {
    $row = array_combine($header, $cells);
    $register[$row['employee']] = (int) round(100 * (float) $row['net']);
}
fclose($f);
verify($register === $net, 'Register does not agree with individual payments.');
foreach (['All', ...array_keys($net)] as $code) {
    $file = "$out/Payslips-$code.pdf";
    $maker->call('payslips', $run + ($code === 'All' ? [] : ['employee' => $code]), 200, $file);
    verify(str_starts_with(file_get_contents($file), '%PDF-'), "Invalid PDF $code.");
}
echo "Register and seven PDF files generated.\n";
$bankFile = "$out/DEMO-ONLY-LandBank.xlsx";
$settle = $key + ['reference' => 'DEMO-NO-TRANSFER-2026-10', 'amount' => array_sum($net)];
if ($task['state'] === 'approved') {
    $approver->call('bank', $key, 403);
    $finance->call('settle', $settle, 409);
}
if ($task['state'] !== 'paid') {
    $finance->call('bank', $key, 200, $bankFile);
}
$bank = IOFactory::load($bankFile)->getSheetByName('Simulation');
verify($bank && $bank->getHighestDataRow() === 8 && str_contains($bank->getCell('A1')->getValue(), 'DO NOT UPLOAD'), 'Unexpected bank workbook.');
foreach (array_keys($net) as $i => $code) {
    $n = $i + 3;
    verify($bank->getCell("A$n")->getValue() === $code && $bank->getCell("B$n")->getValue() === $accounts[$code] && $bank->getCell("C$n")->getValue() === 'DEMO '.$people[$code]['first_name'].' '.$people[$code]['last_name'] && (int) round($bank->getCell("D$n")->getValue() * 100) === $net[$code], "Check bank destination or amount $code.");
}
if ($task['state'] !== 'paid') {
    $finance->call('settle', array_replace($settle, ['amount' => 1]), 422);
    $finance->call('settle', $settle);
}
$finance->call('bank', $key, 409);
$finance->call('settle', $settle, 409);
$events = $maker->call('inspect', $key)['events'];
verify(array_column($events, 'action') === ['submitted', 'reviewed', 'approved', 'exported', 'paid'], 'Unexpected workflow audit sequence.');
verify(array_column($events, 'actor') === array_column([...array_values($officers), $officers['finance']], 'id'), 'Wrong audit actors.');
echo "Six simulated bank rows matched. Duplicate settlement blocked.\n";
$report = $finance->call('report', $month);
verify(! $report['issues'], 'Unresolved statutory reporting issues.');
$expected = ['GSIS remittance' => 2581000, 'PhilHealth EPRS' => 605000, 'Pag-IBIG MCRF' => 160000, 'BIR 1601-C' => 395720, 'GSIS loans' => 120000, 'JO and COS' => 262850];
foreach ($expected as $sheet => $amount) {
    verify(($report['totals'][$sheet] ?? null) === $amount, "Report mismatch on $sheet.");
}
$finance->call('filing', $month, 200, "$out/Statutory-draft.xlsx");
$book = IOFactory::load("$out/Statutory-draft.xlsx");
verify($book->getSheetByName('Exceptions')->getHighestDataRow() === 1, 'Workbook has filing exceptions.');
foreach (['GSIS remittance' => 'I', 'PhilHealth EPRS' => 'H', 'GSIS loans' => 'G'] as $sheet => $column) {
    $sum = 0;
    $ws = $book->getSheetByName($sheet);
    for ($i = 2; $i <= $ws->getHighestDataRow(); $i++) {
        $sum += (int) round($ws->getCell($column.$i)->getValue() * 100);
    }
    verify($sum === $expected[$sheet], "Workbook mismatch in $sheet");
}
foreach (['BIR', 'GSIS', 'PhilHealth', 'Pag-IBIG'] as $agency) {
    $payload = $month + ['agency' => $agency, 'reference' => "DEMO-NOT-FILED-$agency-202610", 'fingerprint' => $report['fingerprint']];
    if (! in_array($agency, array_column($report['receipts'], 'agency'), true)) {
        $report = $finance->call('receipt',$payload);
    }
    $finance->call('receipt',$payload,409);
}
verify(count($report['receipts']) === 4,'Expected four simulated filing receipts.');
$summary = ['agency' => 'Luntian DEMO', 'period' => $month['month'], 'run' => $run['run'], 'notice' => 'Synthetic test only. No bank transfer or statutory submission. Monetary amounts in centavos.', 'totals' => $totals, 'netByEmployee' => $net, 'attendance' => $checks, 'workflow' => $events, 'reports' => $report, 'bankReference' => $settle['reference']];
file_put_contents("$out/validation.json",json_encode($summary,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "PASS. Zero workbook exceptions. Four simulated receipts and duplicate checks verified.\n";
