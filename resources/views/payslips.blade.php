<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Payroll statements</title>
<style>
@page { margin: 40px 44px; }
body {font: 10px "DejaVu Sans",sans-serif;color:#16374a}
h1 {font-size:20px;margin:6px 0} h2 {font-size:13px;margin:10px 0 4px}
section {border-top:5px solid #007367;padding-top:14px}
p {color:#446074;margin:5px 0}
table {border-collapse:collapse;width:100%;margin-bottom:10px}
td {padding:5px 7px;border-bottom:1px solid #dae4ea}
td+td {text-align:right;width:30%}
.total {font-weight:bold;background:#ecf3f6}
.net {margin:14px 0;padding:12px 15px;background:#075a55;color:white;font-size:15px}
small {color:#607483;font-size:9px}
</style></head><body>
@php
    $peso=fn($amount)=>number_format($amount/100,2,'.',',');
    $earnings=['regular'=>'Basic pay after leave loss','overtime'=>'Overtime','premium'=>'Premium','night'=>'Night differential','allowance'=>'Allowance','supplement'=>'Other earnings','midyear'=>'Midyear bonus','year_end'=>'Year-end bonus','cash_gift'=>'Cash gift','thirteenth'=>'13th month'];
    $deductions=['withholding'=>'Withholding tax / (refund)','gsis'=>'GSIS','sss'=>'SSS','philhealth'=>'PhilHealth','pagibig'=>'Pag-IBIG','contract_income_tax'=>'Contract income tax','business_tax'=>'Business tax'];
@endphp
@foreach($rows as $slip)
@php
    $input=$slip['input'];
    $code=$input['employee'];
    $info=$review[$code]??[];
    $lines=$slip['lines'];
@endphp
<section style="{{ $loop->first ? '' : 'page-break-before:always' }}">
<small>CONFIDENTIAL &nbsp; / &nbsp; PAYSLIP &nbsp; / &nbsp; PHP</small>
<h1>{{ $employer }}</h1>
<p>Pay period &nbsp; {{ $run->starts }} &nbsp; – &nbsp; {{ $run->ends }}</p>
<h2>{{ $info['name']??$code }} &nbsp; · &nbsp; {{ $code }}</h2>
<p>{{ isset($input['grade']) ? 'SG '.$input['grade'].' · Step '.$input['step'] : strtoupper($input['contract']['type']??'') }} &nbsp; · &nbsp; {{ $input['minutes']??0 }} credited minutes &nbsp; · &nbsp; {{ $input['overtime_minutes']??0 }} overtime minutes</p>
<h2>Earnings</h2><table>
@foreach($earnings as $key=>$title)
@if(!empty($lines[$key]))<tr><td>{{ $title }}</td><td>{{ $peso($lines[$key]) }}</td></tr>@endif
@endforeach
<tr class="total"><td>Gross pay</td><td>{{ $peso($lines['gross']) }}</td></tr>
<tr><td>Retroactive adjustment</td><td>{{ $peso($lines['retro']) }}</td></tr></table>
<h2>Deductions</h2><table>
@foreach($deductions as $key=>$title)
@if(!empty($lines[$key]))<tr><td>{{ $title }}</td><td>{{ $peso($lines[$key]) }}</td></tr>@endif
@endforeach
@foreach($info['deductions']??[['name'=>'Other deductions','amount'=>$lines['deduction']]] as $item)
<tr><td>{{ $item['name'] }}</td><td>{{ $peso($item['amount']) }}</td></tr>
@endforeach
@foreach($slip['loans']??[] as $item)
<tr><td>GSIS loan {{ $item['reference'] }} · Remaining {{ $peso($item['remaining']) }}</td><td>{{ $peso($item['paid']) }}</td></tr>
@endforeach
<tr class="total"><td>Total deductions</td><td>{{ $peso($lines['statutory']+$lines['deduction']+($lines['gsis_loan']??0)) }}</td></tr></table>
<div class="net">Net pay &nbsp; PHP {{ $peso($lines['net']) }}</div>
<p>Employer contributions &nbsp; {{ $peso($lines['employer_total']??0) }} &nbsp; · &nbsp; Leave loss included in basic pay &nbsp; {{ $peso($lines['salary_loss']??0) }}</p>
<small>Posted payroll {{ $run->id }} · This statement does not confirm bank credit.</small>
</section>
@endforeach
</body></html>
