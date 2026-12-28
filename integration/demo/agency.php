<?php

// Run from payroll engine with the sibling BMS installed. No default seeder or reset.
use App\Domain\Devices\EventIngest;
use App\Domain\Tenancy\CreateTenant;
use App\Domain\Tenancy\Tenancy;
use App\Domain\Timekeeping\Dtr;
use App\Domain\Timekeeping\Months;
use App\Domain\Timekeeping\Schedules;
use App\Http\Controllers\Web\EmployeeController;
use App\Models\AbsenceEntry;
use App\Models\Device;
use App\Models\DtrDay;
use App\Models\EnrollmentGroup;
use App\Models\LeaveType;
use App\Models\OrgValue;
use App\Models\ScheduleTemplate;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    exit;
}
chdir(dirname(__DIR__, 3));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel's console renderer can leave a standalone script with a successful exit code.
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, (get_class($error) === RuntimeException::class ? $error->getMessage() : 'Demo setup failed. Check the local BMS configuration.').PHP_EOL);
    exit(1);
});
if (! $app->environment('local') || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true) || config('mail.default') !== 'log' || ! getenv('LOCALAPPDATA')) {
    throw new RuntimeException('Only local BMS with log mail is supported.');
}
$folder = getenv('LOCALAPPDATA').'/BMS-Payroll-Demo';
if (! is_dir($folder)) {
    mkdir($folder, 0700);
}
$name = 'Municipality of Luntian | PAYROLL DEMO';
$path = $folder.'/officers.json';
if (file_exists($path) || Tenant::where('name', $name)->exists()) {
    throw new RuntimeException('Demo already exists. Refusing to overwrite it.');
}
DB::transaction(function () use ($path, $name) {
    $tenant = app(CreateTenant::class)(['name' => $name, 'mode' => 'standalone', 'timezone' => 'Asia/Manila']);
    app(Tenancy::class)->set($tenant);
    $accounts = [];
    foreach (['preparer' => 'Maya Cruz', 'reviewer' => 'Luis Flores', 'approver' => 'Dina Lopez', 'finance' => 'Noel Garcia'] as $role => $person) {
        $email = "luntian.$role@example.test";
        $password = bin2hex(random_bytes(14)).'Z9!';
        $user = User::create(['name' => "$person (Demo $role)", 'email' => $email, 'password' => $password, 'tenant_id' => $tenant->id, 'role' => 'client_admin', 'password_changed_at' => now()]);
        $accounts[$role] = ['id' => $user->id, 'email' => $email, 'password' => $password];
        if ($role === 'preparer') {
            auth()->setUser($user);
        }
    }
    $group = EnrollmentGroup::firstOrFail();
    $regular = ScheduleTemplate::where('type', 'fixed')->firstOrFail();
    $device = Device::create(['serial' => "LUNTIAN-DEMO-$tenant->id", 'model' => 'X05', 'nickname' => 'Synthetic attendance only', 'enrollment_group_id' => $group->id, 'secret_hash' => hash('sha256', random_bytes(32)), 'status' => 'active', 'paired_at' => now(), 'approved_at' => now(), 'current_series' => 1]);
    $start = CarbonImmutable::parse('2026-10-01', 'Asia/Manila');
    $employees = [];
    $office = [];
    foreach (['Administration', 'Treasury', 'Engineering'] as $unit) {
        $office[] = OrgValue::create(['field' => 'office', 'name' => $unit])->id;
    }
    $roster = [
        ['Ana', 'Reyes', 'permanent', 'Administrative aide'],
        ['Ben', 'Santos', 'permanent', 'Treasury officer'],
        ['Cora', 'Lim', 'permanent', 'Engineer'],
        ['Dan', 'Rivera', 'casual', 'Records assistant'],
        ['Ella', 'Torres', 'jo', 'Field assistant'],
        ['Felix', 'Ramos', 'cos', 'Project consultant'],
    ];
    foreach ($roster as $i => [$first,$last,$type,$position]) {
        $employee = EmployeeController::make(['employee_no' => sprintf('LT-%03d', $i + 1), 'first_name' => $first, 'last_name' => $last, 'employment_type' => $type, 'position' => $position, 'date_hired' => '2026-01-01', 'office_id' => $office[$i % 3]]);
        $employee->groups()->attach($group);
        Schedules::assign([$employee->id], $regular->id, '2026-10-01');
        $employees[] = $employee;
    }
    $leave = AbsenceEntry::create(['kind' => 'leave', 'leave_type_id' => LeaveType::where('code', 'VL')->value('id'), 'date_from' => '2026-10-13', 'date_to' => '2026-10-13', 'portion' => 'whole', 'created_by' => auth()->id()]);
    $leave->employees()->attach($employees[2]);
    $events = [];
    for ($day = $start; $day->month === 10; $day = $day->addDay()) {
        if ($day->isWeekend()) {
            continue;
        }
        foreach ($employees as $i => $employee) {
            if (($i === 1 && $day->day === 12) || ($i === 2 && $day->day === 13)) {
                continue;
            }
            foreach ([($i === 1 && $day->day === 5) ? '08:30' : '08:00', '12:00', '13:00', ($i === 3 && $day->day === 15) ? '18:00' : '17:00'] as $at) {
                $events[] = ['series' => 1, 'seq' => count($events) + 1, 'employee_ref' => ['biometric_id' => $employee->biometric_id], 'occurred_at' => $day->setTimeFromTimeString($at)->utc()->toIso8601ZuluString(), 'method' => 'card', 'direction' => 'none'];
            }
        }
    }
    foreach (array_chunk($events, 48) as $batch) {
        if (app(EventIngest::class)->store($device, $batch)['rejected']) {
            throw new RuntimeException('BMS rejected sample taps.');
        }
    }
    $ids = array_column($employees, 'id');
    app(Dtr::class)->compute($ids, '2026-10-01', '2026-10-31');
    $days = DtrDay::whereBetween('work_date', ['2026-10-01', '2026-10-31'])->get();
    $review = app(Months::class)->review($ids, $start);
    echo json_encode(['tenant' => $tenant->id, 'events' => count($events), 'days' => $days->countBy('state'), 'late' => $days->sum('late_min'), 'ready' => count($review['ready'])]).PHP_EOL;
    if ($days->count() !== 186 || count($review['ready']) !== 6 || $days->where('state', 'complete')->count() !== 130 || $days->sum('late_min') !== 30) {
        throw new RuntimeException('Review computed attendance. Demo transaction rolled back.');
    }
    $out = fopen($path, 'xb');
    $text = json_encode(['tenant' => $tenant->id, 'officers' => $accounts], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (fwrite($out, $text) !== strlen($text)) {
        throw new RuntimeException('Could not store demo credentials.');
    }
    fclose($out);
});
