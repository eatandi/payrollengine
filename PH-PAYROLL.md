# Philippine private payroll

Use a PHP employer and one active frequency per employer. An existing manual profile continues using supplied deductions only. In a development environment run the following commands, replacing 1 with the employer ID printed by the first command.

```powershell
php artisan payroll:employer "PH Demo" PHP
php artisan payroll:rule 1 2026-01-01 12500 --profile=ph-private --frequency=monthly
```

Keep the printed token private. Use [the review page](http://127.0.0.1:8157) with [the monthly sample](public/ph-monthly.json). Verify ₱30,000 gross, ₱1,500 SSS, ₱750 PhilHealth, ₱200 Pag-IBIG, ₱1,007.55 withholding and ₱26,542.45 net. Post only to a demo employer. Use the returned UUID to download a CSV register or call GET /api/v1/runs/{run}/register. Import employee IDs as text to preserve leading zeros.

## Pay calendars

Choose one --frequency when creating the rule. Change it with a future effective date at a cycle boundary. Separate employer records are needed for independent overlapping payroll groups.

| Frequency | Inclusive period | Full salary | Contribution collection |
| --- | --- | --- | --- |
| monthly | Entire month | Monthly salary | Each run |
| semi-monthly | 1–15, 16–last | Half monthly, odd cent to first full half | Second half |
| biweekly | 14 consecutive dates | Monthly × 12 / 26 | Last end date in month, assuming consecutive cycles |

These are employer policy choices. Maintain the 14-day cadence in the HRIS. Review years with 27 pay dates separately. Salary is in centavos per month. Supply scheduled_minutes for the period and paid minutes as minutes. Salary is prorated by paid / scheduled minutes. Salary overtime uses the period salary divided by scheduled minutes. The example multiplier is 1.25. Each pay line rounds half up. Supply approved holiday and night totals as described in the [year-end and premium guide](YEAR-END.md).

## Deductions

The ph-private profile supports ordinary covered employees from 2025. Withholding assumes fully taxable gross less mandatory employee contributions. Supply other post-tax deductions as deduction. Never include the calculated contributions twice. Collection runs require three separately approved monthly_bases in centavos. Omit that object on other runs. Reconcile those bases against the entire month even if this is a partial pay period.

- [SSS employee contribution schedule](https://www.sss.gov.ph/wp-content/uploads/2024/12/2025-SSS-Contribution-Table-rev.pdf) uses the compensation band for sss, including applicable remuneration.
- [PhilHealth advisory](https://www.philhealth.gov.ph/advisories/2025/PA2025-0002.pdf) describes the monthly basic salary for philhealth. Do not use take-home pay.
- [Pag-IBIG Circular 460](https://www.pagibigfund.gov.ph/about_publication_circulars_memberservices.html) covers the fund salary ceiling. Use the applicable monthly fund salary for pagibig.
- [BIR Annex E](https://bir-cdn.bir.gov.ph/local/pdf/Annex%20E%20RR%2011-2018.pdf) supplies the tax tables. Biweekly calculations double the weekly tax on average weekly taxable compensation per [RR 10-2008](https://bir-cdn.bir.gov.ph/BIR/pdf/42126rr%20no.%2010-2008.pdf), rounding the final result once.

Validate applicability, current tables and individual exemptions before live payroll. The profile excludes minimum-wage exemptions, special benefits outside the documented annual calculation, final pay, remittance filings and automatic recalculation of future contribution bases. Do not use it for employees requiring those treatments without separate reconciliation.

## Attendance

Replace minutes and overtime_minutes with an attendance array. Include each scheduled date once. The HRIS supplies already combined lateness and undertime, not raw terminal punches. The following is one day within an array.

```json
{"work_date":"2026-02-02","state":"complete","scheduled_min":480,"combined_min":15,"approved_ot_min":30}
```

This pays 465 regular minutes and 30 overtime minutes. Other states are absent (unpaid), paid_leave (fully paid), and rest (zero scheduled minutes). For salary, all scheduled minutes must reconcile. Incomplete or pending records block calculation.

### Optional read-only HRIS import

Configure HRIS_READ_URL in the payroll .env with a MySQL URL for an account limited to SELECT on employees, dtr_days, month_locks and dtr_flags. Install pdo_mysql for this optional source. Payroll storage remains PostgreSQL. The importer requires locked employee months and a DTR record for every date, so open mid-month cycles must use approved attendance JSON. Never publish rosters, output files or credentials under public/.

Use a private roster with the same dates and pay fields as the sample. For each employee replace minutes and overtime_minutes with a schedule object keyed by work date. Match employee to employee_no exactly. Include scheduled_min and approved_ot_min for each non-rest date. Explicitly add treatment equal to paid_leave or absent for excused days. Omit rest days without overtime.

```json
{"2026-02-02":{"scheduled_min":480,"approved_ot_min":30},"2026-02-03":{"scheduled_min":480,"approved_ot_min":0,"treatment":"paid_leave"}}
```

Run the command with the source tenant ID and two private paths. The output must be a new file. Check the tenant, roster, rates and hours before previewing.

```powershell
php artisan payroll:attendance 1 C:\HR\roster.json C:\HR\review.json
```

## Correcting posted payroll

An employee with a later annual close needs an amended-year review outside this workflow. Supplemental payments reconcile at close. Upload a correction JSON file to the same review page. Provide run_id, reason and replacement. The replacement is one complete employee input in the original period's format, with all revised monthly bases where applicable. Remove derived minutes when using attendance. The browser shows differences only.

For API use, POST /api/v1/adjustments with the three fields. Review corrected and delta. Repeat with the returned digest to record the change. Each new revision compares against the latest corrected result under the original regulation. The original slip is preserved. GET /api/v1/adjustments?pending=1 lists outstanding differences.

The next posted later period containing that employee automatically settles outstanding net differences once. Review negative adjustments and authorization before posting. An omitted or departed employee stays pending. Register columns show current-period wages and taxes plus the separate retro net. Use the adjustments ledger for historical tax and contribution differences. A correction affecting another period's bases requires a separate correction there. No external payments or amended filings are sent.

