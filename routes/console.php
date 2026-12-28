<?php

use App\Payroll\AgencyTemplate;
use App\Payroll\AttendanceImport;
use App\Payroll\Bms;
use App\Payroll\FilingWorkbook;
use App\Payroll\Formulas;
use App\Payroll\GovernmentPay;
use App\Payroll\PayInput;
use App\Payroll\Reconciliation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

Artisan::command('payroll:employer {name} {currency}', function () {
    $data = Validator::make($this->arguments(), ['name' => 'required|string|max:100|unique:employers,name', 'currency' => 'required|regex:/^[A-Z]{3}$/D'])->validate();
    $token = bin2hex(random_bytes(32));
    $id = DB::table('employers')->insertGetId($data + ['token_hash' => hash('sha256', $token)]);
    $this->info("Employer $id. Save this bearer token now.");
    $this->line($token);
});

Artisan::command('payroll:rule {employer_id} {effective} {overtime_bps} {--profile=manual} {--frequency=period} {--script=} {--jo-cap-bps= : Approved LGU contract premium ceiling in basis points} {--schedule= : national-2026, lgu, or agency} {--rates= : Approved JSON grade table in centavos} {--authority= : Ordinance or agency approval reference}', function () {
    $data = Validator::make($this->arguments(), ['employer_id' => 'required|integer|exists:employers,id', 'effective' => 'required|date_format:Y-m-d|after_or_equal:1900-01-01', 'overtime_bps' => 'required|integer|min:0|max:100000'])->validate();

    $data += Validator::make($this->options(), ['profile' => 'required|in:manual,ph-private,ph-government', 'frequency' => 'required|in:period,monthly,semi-monthly,biweekly'])->validate();
    if ($data['profile'] !== 'manual' && ($data['effective'] < '2025-01-01' || $data['frequency'] === 'period' || DB::table('employers')->where('id', $data['employer_id'])->value('currency') !== 'PHP')) {
        $this->error('Use PHP, an explicit calendar and an effective date from 2025.');

        return 1;
    }

    $source = $this->option('schedule');
    $file = $this->option('rates');
    $authority = trim((string) $this->option('authority'));
    $cap = $this->option('jo-cap-bps');
    PayInput::check($cap === null || ($source === 'lgu' && ctype_digit($cap) && (int) $cap <= 10000), 'Only an LGU rule may specify an approved premium cap of 0–10000 bps.');
    if ($source !== null || $file !== null || $authority !== '') {
        PayInput::check($data['profile'] === 'ph-government', 'Salary schedules require government payroll.');
        PayInput::check(in_array($source, ['national-2026', 'lgu', 'agency'], true), 'Choose national-2026, lgu or agency.');
        if ($source === 'national-2026') {
            PayInput::check($file === null && $authority === '', 'The national schedule has a fixed source.');
            PayInput::check(substr($data['effective'], 0, 4) === '2026', 'Use a 2026 effective date for NBC 601.');
            $file = base_path('examples/national-2026.json');
            $authority = 'DBM NBC 601, Annex A';
        } else {
            PayInput::check(is_string($file) && is_file($file) && $authority !== '' && strlen($authority) <= 250, 'Provide --rates and --authority for the approved local or agency schedule.');
        }
        $rates = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        $data['salary_schedule'] = GovernmentPay::schedule($rates, $source, $authority, $source === 'lgu' ? (int) $cap : 2000);
    }
    if ($file = $this->option('script')) {
        $program = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        PayInput::check(is_array($program), 'Expected a JSON formula list.');
        Formulas::run($program, array_fill_keys(Formulas::INPUTS, 0));
        $data['formulas'] = json_encode($program, JSON_THROW_ON_ERROR);
    }

    return DB::transaction(function () use ($data) {
        $id = $data['employer_id'];
        DB::table('employers')->where('id', $id)->lockForUpdate()->first();
        if (DB::table('payruns')->where('employer_id', $id)->where('ends', '>=', $data['effective'])->exists() || DB::table('regulations')->where('employer_id', $id)->where('effective', $data['effective'])->exists()) {
            $this->error('Date already defined or within posted history.');

            return 1;
        }
        DB::table('regulations')->insert($data);
        $this->info('Regulation added.');

        return 0;
    });
});

Artisan::command('payroll:attendance {tenant} {roster} {output}', function () {
    if (! ctype_digit($this->argument('tenant'))) {
        $this->error('Set HRIS_READ_URL and specify a numeric tenant ID.');

        return 1;
    }

    $input = json_decode(file_get_contents($this->argument('roster')), true, 512, JSON_THROW_ON_ERROR);
    $result = Bms::read(fn ($db) => app(AttendanceImport::class)->prepare($db, (int) $this->argument('tenant'), $input));
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $out = fopen($this->argument('output'), 'xb');
    if (fwrite($out, $json) !== strlen($json)) {
        throw new RuntimeException('Incomplete output.');
    }
    fclose($out);
    $this->info('Prepared '.count($result['employees']).' records for review.');
});

Artisan::command('payroll:access {employer} {employee} {--revoke}', function () {
    $id = $this->argument('employer');
    $employee = $this->argument('employee');
    $identity = ['employer_id' => $id, 'employee' => $employee];
    if ($this->option('revoke')) {
        DB::table('employee_access')->where($identity)->delete();
        $this->info('Access revoked.');

        return 0;
    }
    if (! DB::table('payslips as s')->join('payruns as r', 'r.id', '=', 's.run_id')->where('r.employer_id', $id)->where('s.employee', $employee)->exists()) {
        $this->error('Employee has no posted payslips for this employer.');

        return 1;
    }
    $secret = bin2hex(random_bytes(32));
    DB::table('employee_access')->updateOrInsert($identity, ['token_hash' => hash('sha256', $secret), 'expires_at' => now()->addDays(30)]);
    $this->info('Private employee token. Expires in 30 days. Issuing another token revokes this one.');
    $this->line($secret);
});

Artisan::command('payroll:readiness {tenant} {month}', function () {
    $report = Bms::read(fn ($db) => Bms::audit($db, (int) $this->argument('tenant'), $this->argument('month')));
    $this->line(json_encode($report, JSON_PRETTY_PRINT));

    return $report['blockers'] ? 1 : 0;
});

Artisan::command('payroll:reconcile {tenant} {employer} {roster} {register} {output}', function () {
    $employer = DB::table('employers')->select('id', 'currency')->where('id', $this->argument('employer'))->first();
    $tenant = (int) $this->argument('tenant');
    $read = fn ($name) => json_decode(file_get_contents($this->argument($name)), true, 512, JSON_THROW_ON_ERROR);
    $roster = $read('roster');
    $approved = $read('register');
    PayInput::check($employer && $tenant > 0 && ($approved['tenant_id'] ?? null) === $tenant, 'Check employer and source tenant.');
    $input = Bms::read(fn ($db) => app(AttendanceImport::class)->prepare($db, $tenant, $roster));
    $report = app(Reconciliation::class)->compare($employer, $input, $approved);
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $out = fopen($this->argument('output'), 'xb');
    if (fwrite($out, $json) !== strlen($json)) {
        throw new RuntimeException('Incomplete report.');
    }
    fclose($out);
    $this->info(count($report['differences']).' differences. No payroll posted.');

    return $report['matched'] ? 0 : 1;
});

Artisan::command('payroll:filing {employer} {month} {output} {--directory=} {--template=} {--map=}', function () {
    $service = app(FilingWorkbook::class);
    $directory = $this->option('directory') ? json_decode(file_get_contents($this->option('directory')), true, 512, JSON_THROW_ON_ERROR) : [];
    if ($directory) {
        PayInput::check(($directory['employer_id'] ?? null) === (int) $this->argument('employer'), 'Wrong employer directory.');
    }
    $book = $service->posted((int) $this->argument('employer'), $this->argument('month'), $directory);
    if ($this->option('template') || $this->option('map')) {
        PayInput::check($this->option('template') && $this->option('map'), 'Supply both template and map.');
        $map = json_decode(file_get_contents($this->option('map')), true, 32, JSON_THROW_ON_ERROR);
        $book = app(AgencyTemplate::class)->fill($book, $this->option('template'), $map);
    }
    $service->save($book, $this->argument('output'));
    $this->info('Saved draft workbook. Check Exceptions before transferring values.');
});

Artisan::command('payroll:link-bms {tenant}', function () {
    $id = (int) $this->argument('tenant');
    $name = Bms::read(fn ($db) => $db->table('tenants')->where('id', $id)->value('name'));
    PayInput::check($name !== null, 'Unknown BMS tenant.');
    $dir = dirname(base_path()).'/storage/app/private';
    PayInput::check(is_dir($dir), 'Missing BMS private storage.');
    $path = "$dir/payroll-$id.key";
    $token = bin2hex(random_bytes(32));
    DB::transaction(function () use ($id, $name, $path, $token) {
        DB::table('employers')->insert(['name' => "BMS $id - $name", 'currency' => 'PHP', 'bms_tenant_id' => $id, 'token_hash' => hash('sha256', $token)]);
        $file = fopen($path, 'xb');
        chmod($path, 0600);
        PayInput::check(fwrite($file, $token) === strlen($token), 'Could not provision BMS.');
        fclose($file);
    });
    $this->info("Linked BMS tenant $id.");
});
