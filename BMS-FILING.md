# BMS, agency payroll and filing review

## Local validation on 18 December 2026

The adjacent DAI-BMS MySQL database contained a single demo tenant (ID 1). The read-only audit found 15 employees. The table records what was present when checked, including future scheduled dates in December. Coverage uses the full employee table, so investigate hire and separation dates before treating a missing day as an error.

| Month | DTR rows | Completed | Absent | Incomplete | Pending | Excused | Rest | Open flags | Locked employees |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 2026-11 | 420 | 277 | 11 | 6 | 0 | 0 | 126 | 6 | 0 |
| 2026-12 | 434 | 156 | 5 | 6 | 152 | 3 | 112 | 6 | 0 |

All 433 completed rows had combined_min equal to late_min plus undertime_min. They recorded 15 and 10 combined minutes respectively. No employee payroll totals were validated against actual company or agency pay. Neither month passed readiness. No HRIS records were changed, locked or posted.

## Connect and reconcile

Local development has HRIS_LOCAL_BMS=true in the ignored payroll .env. This reads the adjacent Laravel app's MySQL settings at command runtime and sets the session to read-only. For deployment, disable sibling mode and provide HRIS_READ_URL for a restricted account with SELECT on employees, dtr_days, month_locks and dtr_flags. The URL takes precedence. Use the HRIS tenant ID and payroll employer ID separately. Run payroll operations only from a trusted account. Keep personnel data and generated files outside the web root and repository.

```powershell
php artisan payroll:readiness 1 2026-11
php artisan payroll:attendance 1 C:\HR\roster.json C:\HR\review.json
php artisan payroll:reconcile 1 1 C:\HR\roster.json C:\HR\approved.json C:\HR\differences.json
```

Use the [attendance contract](PH-PAYROLL.md) and an authorized compensation roster. Include every non-rest date in schedule. Replace minutes and overtime_minutes with schedule for the importer. Resolve exceptions and lock the source month in BMS. The importer uses the stored combined minutes without charging late minutes again. Reconciliation checks the approved tenant, employer, period, profile, calendar, effective date and overtime rate. It compares all fields shown in [the synthetic register](examples/filings/approved.json), plus any extra named pay lines supplied, to the same preview calculation used by the web app. The register must come independently from HR or accounting. Differences, missing employees or blocked data return nonzero. No posting occurs. Independently confirm roster completeness, pay grades, leave treatment and applicable rules. The command cannot infer rules from an agency circular.

## Government profile

Choose a separate PHP employer for each office. Run the migrations and create the employer once. Substitute its ID below. Select one rule per effective date before posting a period. Dates shown are examples.

```powershell
php artisan migrate --no-interaction
php artisan payroll:employer "Demo Agency" PHP
php artisan payroll:rule 1 2026-01-01 0 --profile=ph-government --frequency=monthly --schedule=national-2026
php artisan payroll:rule 2 2026-01-01 0 --profile=ph-government --frequency=monthly --schedule=lgu --rates=C:\HR\local.json --authority="Approved ordinance reference" --jo-cap-bps=0
php artisan payroll:rule 3 2026-01-01 0 --profile=ph-government --frequency=monthly --schedule=agency --rates=C:\HR\agency.json --authority="Approved agency reference"
```

1. National government uses [DBM NBC 601 Annex A](https://www.dbm.gov.ph/wp-content/uploads/Issuances/2026/National-Budget-Circular/NATIONAL-BUDGET-CIRCULAR-NO.-601_NEW.pdf) for 2026. Check the [transcribed table](examples/national-2026.json) against the applicable authority before release. Replace it with a new effective rule when rates change.
2. LGUs provide their adopted monthly rates and ordinance reference. Missing rows and steps fail validation. No national percentage is assumed.
3. Agency-only rules require an approved agency table and authority. Both custom formats use a JSON object such as `{"11":[2700000,2750000]}` for grade 11, steps 1 and 2, in centavos. Never use these illustrative figures as pay authority.

Use the dashboard salary table or GET /api/v1/salary-schedule?date=2026-11-01 with an employer token. The applicable schedule is retained in each posted snapshot. HR supplies the approved grade and step per period. The engine does not infer service-based promotions. Previous rules without schedules still accept [explicit salary](public/ph-government.json). Use [mixed payroll](public/agency-sample.json) to preview a November national example. It uses synthetic coverage bases, approvals and rates.

### Regular GSIS members

- Supply monthly_bases.gsis, philhealth and pagibig on the collection cutoff, as in the example. Verify coverage with [GSIS](https://www.gsis.gov.ph/active-members/contributions/) and [ECC](https://ecc.gov.ph/wp-content/uploads/2023/12/Employers_-Guide-on-the-ECP.pdf). Special membership and nonstandard insurance require independent treatment.
- Enter approved leave_credit_minutes against the difference between scheduled and paid minutes. Supply workday_minutes instead of salary_loss to calculate monthly salary times uncovered minutes divided by 22 workdays of that duration. See [CSC MC 8](https://www.csc.gov.ph/phocadownload/userupload/irmo/mc/2014/mc08%20s.%202014.pdf). Supply an approved salary_loss when the agency has determined the exact deduction. Leave credits are inputs, not a leave accrual ledger. Overtime pay and exempt allowances require agency approval.
- In agency.bonus provide kind, active at cutoff, completed aggregate service_months, and cutoff_salary in centavos. For midyear also provide satisfactory. Use the [May 15 rules](https://www.dbm.gov.ph/wp-content/uploads/Issuances/2017/Budget%20Circular/BUDGET%20CIRCULAR%20NO.%202017-2.pdf) for service since July 1 of the prior year. For year_end use October 31 pay and January–October service, or immediately preceding pay for authorized separation. The [bonus and cash gift rules](https://www.dbm.gov.ph/wp-content/uploads/Issuances/2016/Budget%20Circular/BUDGET%20CIRCULAR%20NO.%202016%20-%204.pdf) include prorated gifts and separation awards. Use the [first November payroll](https://www.dbm.gov.ph/images/Budget%20Circular%20No.%202024-3.pdf) for active recipients. Confirm eligibility, funding and local authorization before including a bonus. No award is inferred when the object is omitted. Engine-paid awards share the annual benefit exclusion. Do not repeat them in annual opening balances.
- Supply agency.loans only at month close in authorized priority order, with reference, billed due and outstanding balance. Collections respect the supplied balance and a ₱5,000 monthly net floor for loan collections, using prior cutoffs and current pay. See [2026 GAA section 62](https://www.dbm.gov.ph/wp-content/uploads/GAA/GAA2026/VolumeIB/GENPRO.pdf). Review the GSIS loans sheet for deferred amounts. Import the current billing each month. No automatic interest, carry-forward or transmission occurs. Reconcile changes to posted loan collections and award instructions separately.

### Individual JO and COS payments

Use contract.type jo or cos. Choose daily with day_minutes, hourly using approved minutes, or output with accepted units. Rates and overtime_pay are centavos. Supply premium_bps, income_tax_bps and business_tax_bps explicitly. Deductions are based on gross contract fees including the premium and approved overtime. Confirm the actual tax base, declarations and applicable rates separately. No GSIS employee deductions, regular employee bonuses or compensation annualization are applied. The filing workbook separates contractor amounts from employee compensation. It does not generate contractor tax certificates.

[CSC–COA–DBM Joint Circular 1 of 2025](https://www.dbm.gov.ph/wp-content/uploads/Issuances/2025/Joint-Circular/CSC-COA-DBM-JOINT-CIRCULAR-NO.-1%2C-s.-2025.pdf) excludes LGU engagements. For LGU rules, --jo-cap-bps defaults to zero. Set it only under the applicable approved local authority. Other government rules cap the input at 2,000 basis points. Verify contract funding and worker classification before posting.

## Filing templates

Use [the government workbook](examples/filings/ph-government.xlsx), [private workbook](examples/filings/ph-private.xlsx) or [synthetic worked example](examples/filings/government-demo.xlsx). These are review worksheets, not government-issued files. Use the administration screen or GET /api/v1/filings/YYYY-MM with an employer token to generate a workbook without identity details. The local command can merge a private [member directory](examples/filings/directory.json). Use string identifiers with leading zeros. Supply the correct employer_id, and sss instead of gsis for private members.

```powershell
php artisan payroll:filing 1 2026-11 C:\HR\draft.xlsx --directory=C:\HR\members.json
php artisan payroll:filing 1 2026-11 C:\HR\filled.xlsx --directory=C:\HR\members.json --template=C:\HR\agency.xlsx --map=C:\HR\mapping.json
```

Use only trusted, reviewed, macro-free .xlsx files. Copy [the sample mapping](examples/filings/mapping.json), replace the sample sheet names, cell layout and SHA-256 using Get-FileHash, and check the entire output in Excel. Each block copies source columns from first through last_source (default last data row) into the designated sheet starting at start, with a last_target capacity limit. optional lists source columns permitted to be empty. The mapper refuses changed templates, missing required values, insufficient space and populated target cells. It does not certify official formats or preserve every proprietary Excel feature.

Amounts use period end dates and latest corrections rather than a cash disbursement ledger. Reconcile actual payment dates, balances outside the engine, benefit caps, amendments, member changes, unsettled corrections and missing contribution bases before filing. Annual worksheet values include engine YTD activity and separate annual close figures. Verify against [BIR 1601-C](https://bir-cdn.bir.gov.ph/local/pdf/1601C%20Jan%202018%20Annex%20C.pdf), [1604-C](https://bir-cdn.bir.gov.ph/local/pdf/1604-C%20Guidelines%20Jan%202018%20Final.pdf) and [2316](https://bir-cdn.bir.gov.ph/local/pdf/2316%20Sep%202021%20ENCS_Final_corrected.pdf). Use the applicable [SSS collection process](https://www.sss.gov.ph/download-forms-and-electronic-applications/), GSIS agency remittance file, [PhilHealth EPRS](https://www.philhealth.gov.ph/downloads/employer/EPRS_v2.1_UserManual.pdf) and [Pag-IBIG MCRF instructions](https://www.pagibigfund.gov.ph/document/pdf/dlforms/providentrelated/Instructions%20in%20Encoding%20of%20MCRF.pdf). No electronic return, payment or portal submission is made.
