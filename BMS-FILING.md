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

Choose a separate PHP employer for the agency. The example uses employer 1 and a January 2026 start. The rule's zero overtime multiplier is intentional because this profile accepts agency-approved overtime amounts directly.

```powershell
php artisan payroll:employer "Demo Agency" PHP
php artisan payroll:rule 1 2026-01-01 0 --profile=ph-government --frequency=monthly
```

[Government example](public/ph-government.json) uses centavos. The profile covers salaried regular GSIS members only. The importer excludes JO and COS from that path. HR must confirm actual coverage and special membership separately. The profile uses [GSIS contribution guidance](https://www.gsis.gov.ph/active-members/contributions/) for 9% employee and 12% agency shares on the supplied actual monthly salary, plus [ECC public-sector guidance](https://ecc.gov.ph/wp-content/uploads/2023/12/Employers_-Guide-on-the-ECP.pdf) for the ₱100 agency EC. Shared PhilHealth, Pag-IBIG and withholding logic is documented in [Philippine payroll](PH-PAYROLL.md).

- agency.coverage must be gsis-regular. Set monthly_bases.gsis instead of sss in collection runs.
- leave_credit_minutes covers approved lost time. Provide salary_loss in centavos for the remaining uncovered time. Supply overtime_pay in centavos for approved overtime and exempt_allowance for the authorized exempt part of allowance. The engine checks consistency. It does not infer agency-specific divisors, leave conversions, exemptions, grade or step.
- Private holiday multipliers and 13th-month awards are disabled. Government midyear and year-end bonuses, cash gifts, special GSIS rates, loans and JO/COS vendor taxation need separate authorization and treatment. At December close use annual opening balances with thirteenth_paid zero. Confirm external tax and benefit amounts with payroll staff.

## Filing templates

Use [the government workbook](examples/filings/ph-government.xlsx), [private workbook](examples/filings/ph-private.xlsx) or [synthetic worked example](examples/filings/government-demo.xlsx). These are review worksheets, not government-issued files. Use the administration screen or GET /api/v1/filings/YYYY-MM with an employer token to generate a workbook without identity details. The local command can merge a private [member directory](examples/filings/directory.json). Use string identifiers with leading zeros. Supply the correct employer_id, and sss instead of gsis for private members.

```powershell
php artisan payroll:filing 1 2026-11 C:\HR\draft.xlsx --directory=C:\HR\members.json
php artisan payroll:filing 1 2026-11 C:\HR\filled.xlsx --directory=C:\HR\members.json --template=C:\HR\agency.xlsx --map=C:\HR\mapping.json
```

Use only trusted, reviewed, macro-free .xlsx files. Copy [the sample mapping](examples/filings/mapping.json), replace the sample sheet names, cell layout and SHA-256 using Get-FileHash, and check the entire output in Excel. Each block copies source columns from first through last_source (default last data row) into the designated sheet starting at start, with a last_target capacity limit. optional lists source columns permitted to be empty. The mapper refuses changed templates, missing required values, insufficient space and populated target cells. It does not certify official formats or preserve every proprietary Excel feature.

Amounts use period end dates and latest corrections rather than a cash disbursement ledger. Reconcile actual payment dates, balances outside the engine, benefit caps, amendments, member changes, unsettled corrections and missing contribution bases before filing. Annual worksheet values include engine YTD activity and separate annual close figures. Verify against [BIR 1601-C](https://bir-cdn.bir.gov.ph/local/pdf/1601C%20Jan%202018%20Annex%20C.pdf), [1604-C](https://bir-cdn.bir.gov.ph/local/pdf/1604-C%20Guidelines%20Jan%202018%20Final.pdf) and [2316](https://bir-cdn.bir.gov.ph/local/pdf/2316%20Sep%202021%20ENCS_Final_corrected.pdf). Use the applicable [SSS collection process](https://www.sss.gov.ph/download-forms-and-electronic-applications/), GSIS agency remittance file, [PhilHealth EPRS](https://www.philhealth.gov.ph/downloads/employer/EPRS_v2.1_UserManual.pdf) and [Pag-IBIG MCRF instructions](https://www.pagibigfund.gov.ph/document/pdf/dlforms/providentrelated/Instructions%20in%20Encoding%20of%20MCRF.pdf). No electronic return, payment or portal submission is made.
