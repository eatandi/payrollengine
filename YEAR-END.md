# Year-end payroll and employee access

This workflow covers ordinary Philippine private-sector employees eligible for the configured benefits. All monetary inputs use centavos. Use a separate demo employer with PHP currency, a monthly ph-private rule effective 2026-01-01 and no earlier runs for the following test.

## Reproduce the December example

1. Open the [review page](http://127.0.0.1:8157) with the demo employer token. Preview [13th-month payroll](examples/13th-month.json). Check the full roster and projected earnings before posting. This example credits ₱30,000 for E001. Posting creates records only. It does not send money.
2. Preview [December payroll](public/ph-december.json). Annual basic salary totals ₱360,000. The supplemental credit leaves zero 13th-month balance. Taxable compensation is ₱330,600, annual tax ₱12,090 and earlier withholding ₱11,083.05. The remaining ₱1,006.95 is withheld, leaving ₱26,543.05 net. Download the register after posting.
3. The same files work with POST /api/v1/preview and POST /api/v1/runs using the returned digest. Keep actual personnel data out of public/ and examples/.

## Settlement and tax

The [DOLE 2026 advisory](https://bwc.dole.gov.ph/wp-content/uploads/2026/11/LA-21-26-Guidelines-on-the-Payment-of-Thirteenth-Month-Pay.pdf) describes eligibility, one twelfth of basic earnings and the December 24 payment deadline. Confirm eligibility externally. A December month-end calculation alone may be too late. Schedule payment through your bank separately.

One supplemental run per employer and year can overlap the ordinary period. Use kind thirteenth and the same December 1–24 date for starts and ends. Post after earlier ordinary runs and before closing the year. Include all eligible recipients. opening_basic is this employer's basic earnings missing from posted history. remaining_basic is the approved forecast through December 31. external_paid is 13th-month pay already disbursed outside the engine by this employer. Earlier payroll rows can also include thirteenth_advance up to the supported cumulative ceiling of ₱90,000. These amounts are credited automatically. The supplemental run defers tax on excess benefits to annual reconciliation. Review tax timing before use.

The last regular December cycle requires annual on every employee. Use zeros to affirm complete in-engine history. The engine sums posted periods ending in the year using each latest corrected slip. Never repeat those figures in external opening balances.

| annual field | Amount missing from payroll history |
| --- | --- |
| basic | Current employer's eligible basic earnings |
| taxable | Taxable compensation after statutory exclusions, including prior employers and any taxable excess already recognized externally |
| withheld | Prior withholding from external records |
| benefits | Other benefits sharing the exemption, including relevant prior-employer benefits, excluding thirteenth_paid |
| thirteenth_paid | Current employer's external 13th-month payments, including external_paid above |

The [TRAIN law](https://lawphil.net/statutes/repacts/ra2017/ra_10963_2017.html) supplies the annual brackets and shared ₱90,000 exclusion. The engine adds incremental taxable benefits above the exclusion and subtracts prior withholding from annual tax. Negative withholding increases net pay. Overpaid bonuses and a negative final net block posting. The close covers employees in the submitted roster only. Check missing prior periods, leavers, year-crossing pay dates, eligibility and previous-employer balances independently. Amended returns, separation payroll, BIR forms and electronic filing are outside this workflow.

Ordinary regular pay counts toward basic earnings. Use nonbasic_minutes for regular paid minutes excluded under your policy, such as eligible holiday exclusions. Overtime, premium uplifts, allowances and formula awards are excluded from basic earnings. Integrated benefits under special agreements require separate review.

## Premiums and employer costs

Add premiums to a ph-private employee. These are approved subsets of the existing paid and overtime minutes. Do not add the hours again. Classify local worked time in the 22:00–06:00 window separately for ordinary and overtime hours. The importer cannot infer classification from combined lateness.

```json
[{"type":"regular_holiday","minutes":480,"overtime_minutes":60,"night_minutes":120,"night_overtime_minutes":60}]
```

Use each type once per employee and keep groups disjoint. The [DOLE handbook](https://nwpc.dole.gov.ph/wp-content/uploads/2024/11/Workers-Statutory-Monetary-Benefits-Handbook-2024-Edition.pdf) provides the worked-day multipliers. ordinary uses 100%, rest and special 130%, special_rest 150%, regular_holiday 200% and regular_holiday_rest 260%. Overtime on nonordinary days uses 130% of the applicable rate. Night differential adds 10% of the applicable regular or overtime rate. At ₱100/hour the example adds ₱800 above regular pay, ₱260 overtime and ₱66 night pay. Supply unworked paid holidays in approved paid time separately. Double holidays, automatic holiday calendars and bespoke agreements require separate rules.

Employer amounts appear separately from net pay. See the [SSS schedule](https://www.sss.gov.ph/pay-contribution), [employees’ compensation table](https://www.sss.gov.ph/employees-compensation-program/), [PhilHealth advisory](https://www.philhealth.gov.ph/advisories/2025/PA2025-0002.pdf) and [Pag-IBIG guidance](https://www.dbm.gov.ph/wp-content/uploads/Issuances/2024/Circular-Letter/CIRCULAR-LETTER-NO-2024-2-DATED-FEBRUARY-01-2024.pdf). The employer total includes SSS, EC, the balance of the shared PhilHealth premium and employer Pag-IBIG. These use the same monthly collection cycles and approved bases as employee deductions.

## Employee self-service

After a payslip is posted, run the first command with the correct employer ID and employee code. Verify identity before handing over the secret privately. Use the second command to revoke it.

```powershell
php artisan payroll:access 1 E001
php artisan payroll:access 1 E001 --revoke
```

The [employee portal](http://127.0.0.1:8157/employee) displays and prints the employee's original posted statements, including corrections on the later settlement slip. GET /api/v1/me/slips?page=1 accepts the personal bearer token and returns twelve records per page. Tokens expire in 30 days and rotate on reissue. Signing out clears the browser view. Revoke access on departure and before reusing a code. Never reassign employee numbers across people. Use HTTPS outside localhost. This is independent of HRIS sign-in.

## Regulation formulas

Attach a JSON formula list when creating a new effective rule. Substitute your employer ID and a future unposted cycle boundary.

```powershell
php artisan payroll:rule 1 2027-01-01 12500 --profile=ph-private --frequency=monthly --script=examples/attendance-bonus.json
```

The [sample formula](examples/attendance-bonus.json) pays 2.5% of regular pay capped at ₱500 for at least 4,800 paid minutes. Rules snapshot the program with the run. Each ordered step posts one taxable earning. Use nonnegative integer constants, earlier step codes or regular, overtime, premium, night, allowance, minutes and overtime_minutes. Expressions are [operator, left, right]. Supported operations are add, subtract (floor zero), min, max, bps (half-up), at_least (1 or 0) and when (right if left is positive, otherwise zero). Nest conditions inside an earning. Each top-level step contributes to pay. A rule allows 20 steps and eight nested operations. No PHP or C# is evaluated. Upstream C# scripts, SDKs and regulation packages require translation.
