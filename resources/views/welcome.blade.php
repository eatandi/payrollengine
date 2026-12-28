<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Payroll Engine · Run review</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f5f7fa;color:#132b39;font:15px/1.5 system-ui}header{background:#112e3b;color:white}main,nav{max-width:1120px;margin:auto;padding:0 5%}nav,.bar{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}nav{height:74px;font-weight:650}nav small{color:#88e1c9}b{color:#137963;font-size:12px;letter-spacing:.12em}main{padding-block:48px}h1{font-size:36px;letter-spacing:-1.4px;margin:6px 0}p{margin:4px 0 20px;color:#536676}section{border:1px solid #dae1e6;border-radius:14px;background:white;padding:24px;margin:20px 0}label{font-weight:600;display:block;flex:1;min-width:190px}input,button{font:inherit;border-radius:7px;padding:10px 14px}input{width:100%;margin-top:7px;border:1px solid #cbd6dd;font-weight:400}button{background:#087761;border:0;color:white;cursor:pointer;font-weight:600}button:disabled{opacity:.45;cursor:default}a{color:#087761}table{border-collapse:collapse;width:100%;font-variant-numeric:tabular-nums}td,th{text-align:right;padding:12px;border-bottom:1px solid #e3e9ee}td:first-child,th:first-child{text-align:left}th{font-size:13px;color:#516575}td:last-child{font-weight:650}strong{font-size:24px;display:block}#status{overflow-wrap:anywhere}#scroll{overflow:auto;max-height:440px;margin:22px 0}thead{position:sticky;top:0;background:#eff5f5}
</style>
<header><nav><span>Payroll Engine</span><a style="color:#88e1c9" href="{{ url('/employee') }}">Employee payslips</a></nav></header>
<main>
<b>PAYROLL OPERATIONS</b>
<h1>Review a payrun</h1>
<p>Review attendance, earnings, contributions and corrections before posting.</p>
<section>
<form id="form">
<div class="bar">
<label>Employer token<input id="token" type="password" autocomplete="off" required placeholder="Enter bearer token"></label>
<label>Payroll file<input id="file" type="file" accept=".json" required></label>
</div><br>
<div class="bar"><a href="{{ asset('sample.json') }}" download>Hourly sample</a><a href="{{ asset('ph-monthly.json') }}" download>PHP monthly sample</a><a href="{{ asset('ph-government.json') }}" download>Government sample</a><a href="{{ asset('agency-sample.json') }}" download>Grades and JO/COS sample</a><a href="{{ asset('ph-december.json') }}" download>Year-end sample</a><button id="preview">Preview payrun</button></div>
</form></section>
<p id="status" role="status">Select a file to review its totals and employee breakdown.</p>
<section id="review" hidden>
<div class="bar" id="totals"></div>
<div id="scroll"><table><thead><tr><th>Employee</th><th>Grade / type</th><th>Regular</th><th>Leave loss¹</th><th>Midyear</th><th>Year end</th><th>Cash gift</th><th>Overtime</th><th>Premium</th><th>Night</th><th>Extra</th><th>13th month</th><th>Allowance</th><th>Gross</th><th>GSIS</th><th>SSS</th><th>PhilHealth</th><th>Pag-IBIG</th><th>Withholding</th><th>GSIS loans</th><th>Contract tax</th><th>Business tax</th><th>Other</th><th>Retro</th><th>Employer costs</th><th>Net</th></tr></thead><tbody id="rows"></tbody></table></div>
<div class="bar"><span>¹ Leave loss is already included in regular pay.</span><button id="post">Post payrun</button></div>
</section>
<section>
<div class="bar"><label>Posted run ID<input id="run" placeholder="Run UUID"></label><button id="export" type="button">Download register</button></div>
</section>
<section>
<b>PHILIPPINE FILING WORKSHEETS</b>
<p>Download draft figures from posted payroll. Check missing member IDs, corrections and exemptions before filing.</p>
<div class="bar"><label>Period ending in<input id="filingMonth" type="month"></label><button id="filing" type="button">Download Excel workbook</button></div>
<p id="filingStatus" role="status"></p>
</section>
<section>
<b>GOVERNMENT SALARY SCHEDULE</b>
<p>Use the employer token above to check the approved monthly salary for a grade and step.</p>
<div class="bar"><label>Effective on<input id="salaryDate" type="date"></label><button id="loadSchedule" type="button">View salary table</button></div>
<p id="scheduleStatus" role="status"></p>
<div style="max-height:360px;overflow:auto"><table id="scheduleTable" hidden><thead><tr><th>Grade</th>@for($step=1;$step<=8;$step++)<th>Step {{ $step }}</th>@endfor</tr></thead><tbody id="rates"></tbody></table></div>
<details><summary>Schedule options</summary>
<p>National government uses the 2026 DBM table. LGU rates require an approved local schedule. Agency-only rates come exclusively from the supplied agency table. An empty cell means the step is unavailable.</p>
</details>
</section>
</main>
<script>
const el=id=>document.getElementById(id);
let payload, adjustment;
function reset(){payload=null;el('review').hidden=true;el('status').textContent='Preview required.'}
el('form').oninput=reset;
let lookup=0;
function clearRates(){
 lookup++;el('scheduleTable').hidden=true;el('scheduleStatus').textContent='';el('rates').replaceChildren();
}
el('token').oninput=el('salaryDate').oninput=clearRates;
el('loadSchedule').onclick=async()=>{
 clearRates();
 const request=lookup,date=el('salaryDate').value,token=el('token').value.trim();
 try{
 if(!date||!token)throw Error('Enter your employer token and select a date.');
 const response=await fetch(@json(url('/api/v1/salary-schedule'))+'?date='+encodeURIComponent(date),{headers:{Accept:'application/json',Authorization:'Bearer '+token},cache:'no-store'});
 const result=await response.json();
 if(request!==lookup)return;
 if(!response.ok)throw Error(result.message||'Cannot retrieve salary schedule.');
 const label={'national-2026':'National government 2026',lgu:'LGU',agency:'Agency only'};
 el('scheduleStatus').textContent=label[result.source]+' · '+result.authority+' · Effective '+result.effective+' · PHP';
 const format=new Intl.NumberFormat('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
 for(const [grade,steps] of Object.entries(result.rates)){
 const row=el('rates').insertRow();row.insertCell().textContent=grade;
 for(let i=0;i<8;i++)row.insertCell().textContent=steps[i]?format.format(steps[i]/100):'—';
 }
 el('scheduleTable').hidden=false;
 }catch(error){if(request===lookup)el('scheduleStatus').textContent=error.message}
};
async function send(path,body){
 const response=await fetch(@json(url('/api/v1'))+'/'+path,{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json',Authorization:'Bearer '+el('token').value.trim()},body:JSON.stringify(body)});
 const result=await response.json();
 if(!response.ok)throw Error(result.message||'Request failed');
 return result;
}
function busy(value){for(const id of ['token','file','preview','post'])el(id).disabled=value}
el('form').onsubmit=async event=>{
 event.preventDefault();reset();busy(true);
 try{
 const input=JSON.parse(await el('file').files[0].text());
 if(!input||typeof input!=='object')throw Error('Choose a payroll or correction JSON file.');
 delete input.digest;
 adjustment=Object.hasOwn(input,'replacement');
 const result=await send(adjustment?'adjustments':'preview',input);
 if(adjustment){
 result.totals=result.delta;
 result.slips=[{input:result.corrected.input,lines:result.delta}];
 }
 el('post').textContent=adjustment?'Record correction':'Post payrun';
 const money=n=>{const digits=String(Math.abs(n)).padStart(3,'0');return (n<0?'−':' ')+digits.slice(0,-2).replace(/\B(?=(\d{3})+(?!\d))/g,',')+'.'+digits.slice(-2)};
 el('status').textContent=adjustment?'Change to run '+input.run_id+' · '+input.reason+' · Differences only':(result.kind==='thirteenth'?'13th month':result.rule.frequency)+' · '+result.rule.profile+' · '+result.starts+' – '+result.ends+'   ·   '+result.count+' employees   ·   '+result.currency+'   ·   Overtime '+result.rule.overtime_bps/100+'%';
 el('totals').replaceChildren();
 for(const [label,key] of [['Gross pay','gross'],['Statutory','statutory'],['Other deductions','deduction'],['Retro','retro'],['Employer costs','employer_total'],['Net pay','net']]){
 const item=document.createElement('div');item.textContent=label;
 const amount=document.createElement('strong');amount.textContent=money(result.totals[key]);item.append(amount);el('totals').append(item);
 }
 const rows=document.createDocumentFragment();
 for(const slip of result.slips){
 const row=document.createElement('tr');
 row.insertCell().textContent=slip.input.employee;
 row.insertCell().textContent=slip.input.grade?'SG '+slip.input.grade+' / '+slip.input.step:(slip.input.contract?.type?.toUpperCase()||'—');
 for(const key of ['regular','salary_loss','midyear','year_end','cash_gift','overtime','premium','night','supplement','thirteenth','allowance','gross','gsis','sss','philhealth','pagibig','withholding','gsis_loan','contract_income_tax','business_tax','deduction','retro','employer_total','net'])row.insertCell().textContent=money(slip.lines[key]??0);
 rows.append(row);
 }
 el('rows').replaceChildren(rows);
 payload={...input,digest:result.digest};el('review').hidden=false;
 }catch(error){el('status').textContent=error.message}finally{busy(false)}
};
el('post').onclick=async()=>{
 if(!payload||!confirm(adjustment?'Record this difference for the next eligible run?':'Post this payroll and lock the period?'))return;
 busy(true);
 try{
 const result=await send(adjustment?'adjustments':'runs',payload);
 reset();el('status').textContent=(adjustment?'Recorded correction ':'Posted run ')+result.id;
 }catch(error){el('status').textContent=error.message}finally{busy(false)}
};
el('export').onclick=async()=>{
 try{
 const id=el('run').value.trim();
 if(!/^[a-f0-9-]{36}$/i.test(id))throw Error('Enter the posted run UUID.');
 const response=await fetch(@json(url('/api/v1/runs'))+'/'+id+'/register',{headers:{Authorization:'Bearer '+el('token').value.trim()}});
 if(!response.ok)throw Error('Cannot retrieve register. Check your run ID and employer token.');
 const a=document.createElement('a');
 a.href=URL.createObjectURL(await response.blob());a.download='register-'+id+'.csv';a.click();
 setTimeout(()=>URL.revokeObjectURL(a.href),1000);
 }catch(error){el('status').textContent=error.message}
};
el('filing').onclick=async()=>{
 const status=el('filingStatus'),month=el('filingMonth').value;
 try{
 if(!month||!el('token').value.trim())throw Error('Enter the employer token and select a month.');
 el('filing').disabled=true;status.textContent='Preparing workbook…';
 const response=await fetch(@json(url('/api/v1/filings'))+'/'+month,{headers:{Authorization:'Bearer '+el('token').value.trim(),Accept:'application/json'},cache:'no-store'});
 if(!response.ok)throw Error((await response.json()).message||'Check employer and period.');
 const a=document.createElement('a');
 a.href=URL.createObjectURL(await response.blob());a.download='draft-'+month+'.xlsx';a.click();
 setTimeout(()=>URL.revokeObjectURL(a.href),1000);status.textContent='Draft ready. No submission made.';
 }catch(error){status.textContent=error.message}finally{el('filing').disabled=false}
};
</script>
</html>
