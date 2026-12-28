# HRIS Payroll Engine

Standalone Laravel 13 implementation of hourly and salaried payruns inspired by [Payroll Engine](https://github.com/Payroll-Engine). This uses its own API and JSON format. The parent HRIS remains the system of record for employee identity, approved time, rates and deductions. The optional attendance importer prepares a file for review. It never posts payroll.

## Local demo

This workspace has an ignored .env and migrated PostgreSQL 18 databases on 127.0.0.1 port 55439. After reboot, start this development cluster if it is stopped.

```powershell
& 'C:\Program Files\PostgreSQL\18\bin\pg_ctl.exe' -D "$env:LOCALAPPDATA\hris-payroll-pg-28409" -l "$env:LOCALAPPDATA\hris-payroll-pg-28409\server.log" -o "-p 55439 -h 127.0.0.1" start
```

For a separate installation use 64-bit PHP 8.3+ with BCMath and PDO PostgreSQL. Run composer install, copy .env.example to .env, configure a dedicated PostgreSQL database and user, then run php artisan key:generate and php artisan migrate. Serve only public/ and protect the project directory from direct web access.

Create a demo employer once. Save the token privately and substitute the printed employer ID for 1 below. USD and 150% overtime are synthetic examples. Use a separate employer for real data.

```powershell
php artisan payroll:employer Demo USD
php artisan payroll:rule 1 2026-01-01 15000
php artisan serve --host=127.0.0.1 --port=8157
```

Skip the serve command while the local server is running. Open [the review page](http://127.0.0.1:8157), enter the token and select public/sample.json. Expected gross is 3,116.00 and net is 2,941.00. Preview writes no payrun. Posting locks the entire employer period. Use adjustment records to correct posted slips.

## HRIS contract

Send JSON with Authorization bearer token and Accept application/json. Each token grants full access to one employer. Use TLS outside localhost. Keep credentials out of browser storage and source control.

- POST /api/v1/preview with the [sample structure](public/sample.json). Check the returned employee count and individual lines against the approved roster. The engine cannot detect omitted employees.
- POST /api/v1/runs with the same input plus the returned digest at the top level. Returns 201 and a run ID. A matching retry returns 200. A changed preview or overlapping period returns 409. Invalid inputs return 422.
- GET /api/v1/runs lists runs. GET /api/v1/runs/{id} includes paginated slips. Use ?page=2 for subsequent pages.
- GET /api/v1/runs/{id}/slips/{employee} returns one employee's input and calculated lines.

Use inclusive YYYY-MM-DD dates, up to 366 days and 10,000 unique employee codes. Use two-decimal currencies only. All amounts are integer hundredths. Regular and overtime minutes are separate. Each time line rounds half up once after multiplying hourly rate by minutes and basis points and dividing by 600000. Regular uses 10000 basis points. The latest rule effective on or before the start applies. Split periods at rule changes. Gross includes allowance. Net subtracts employee statutory amounts and the supplied post-tax deduction, then adds pending net corrections. Negative net fails the batch.

Posting locks the employer row, recalculates, checks the digest and writes snapshots in batches of 500 within one transaction. Use the application for all writes. Direct SQL can bypass application-level history checks.

## Tests

Use a dedicated, migrated payroll_test database on the same host. For a fresh test database in PowerShell run the following in a separate terminal.

```powershell
$env:DB_DATABASE='payroll_test'
php artisan migrate
php artisan test
```

The bulk test verifies totals, row count and query count on synthetic data. Measure end-to-end latency with representative HRIS exports before rollout.


## Philippine payroll and attendance
See [the setup and reconciliation guide](PH-PAYROLL.md) for salary, attendance import, the three calendars, statutory deductions, corrections, limits and source references. This independent implementation does not include the upstream scripting runtime, SDK, employee portal or full reporting suite. Use a dedicated low-privilege database role, separate operator approval and backups before deployment.
See [year-end payroll and employee access](YEAR-END.md) for the December workflow, annual tax, employee portal, employer costs, premium inputs, and formula language.
See [BMS integration, government payroll and filing templates](BMS-FILING.md) for read-only attendance checks, approved-register reconciliation and agency worksheet exports.
