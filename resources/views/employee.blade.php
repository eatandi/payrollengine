<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>My payslips · Payroll Engine</title>
<style>
*{box-sizing:border-box}body{margin:0;color:#163746;background:#f3f6f8;font:16px/1.5 system-ui}header{background:#102e3b;color:white;padding:20px 5%;font-weight:650}main{max-width:860px;margin:auto;padding:40px 5%}section,article{padding:24px;background:white;border:1px solid #dae4e8;border-radius:14px;margin:18px 0}h1,h2,h3,p{margin:0 0 12px}p{color:#476575}h2{font-size:20px}button,input,select{padding:12px 15px;font:inherit;border:1px solid #bdcbd1;border-radius:8px;max-width:100%}input{width:100%;margin:8px 0 18px}button{background:#087761;border:0;color:white;cursor:pointer}button:disabled{opacity:.4}nav,dl>div{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}dd{margin:0;font-variant-numeric:tabular-nums;font-weight:600}dl>div{padding:7px 0;border-bottom:1px solid #e7eef1}strong{display:block;font-size:32px;color:#087761}h3{font-size:15px;margin-top:20px}small{letter-spacing:1px;color:#476575}#error{color:#983d21}@media print{nav,header,form,button,#error,h1{display:none}body{background:white}main,article{padding:0;border:none}dl>div{padding:3px}article{break-inside:avoid}}
</style>
<header>Payroll Engine &nbsp; / &nbsp; Employee self-service</header>
<main>
<h1>My payslips</h1>
<form id="login">
<section>
<p>Use the personal access token issued by your payroll team.</p>
<label>Employee token<input type="password" id="token" required autocomplete="off"></label>
<button>View payslips</button>
</section>
</form>
<p id="error" role="alert"></p>
<div id="account" hidden>
<nav><select id="period" aria-label="Pay period"></select><button id="previous">Newer</button><button id="older">Older</button><button id="logout">Sign out</button></nav>
<article id="statement"></article>
<button onclick="window.print()">Print or save PDF</button>
</div>
</main>
<script>
const el=id=>document.getElementById(id);
let token='',page=1,data,session=0;
function clearAccount(){
 session++;token='';data=null;el('token').value='';el('account').hidden=true;el('login').hidden=false;
 for(const id of ['error','period','statement'])el(id).replaceChildren();
}
function render(){
 const slip=data.slips[el('period').selectedIndex],root=el('statement');
 root.replaceChildren();
 const add=(tag,text,parent=root)=>{const node=document.createElement(tag);node.textContent=text;parent.append(node);return node};
 const money=n=>{const d=String(Math.abs(n)).padStart(3,'0');return (n<0?'−':'')+d.slice(0,-2).replace(/\B(?=(\d{3})+(?!\d))/g,',')+'.'+d.slice(-2)};
 add('h2',data.employer+' · '+data.employee);
 add('p',slip.starts+' – '+slip.ends+'  ·  '+slip.minutes+' paid minutes  ·  '+slip.overtime_minutes+' overtime minutes');
 add('small','NET PAY · '+data.currency);add('strong',money(slip.lines.net));
 function group(title,values,labels){
 const keys=Object.keys(labels).filter(key=>values[key]!=null&&values[key]!==0);
 if(!keys.length)return;
 add('h3',title);const list=add('dl','');
 for(const key of keys){const line=add('div','',list);add('dt',labels[key],line);add('dd',money(values[key]),line)}
 }
 if(slip.grade)add('p','Salary grade '+slip.grade+' · Step '+slip.step);
 if(slip.classification)add('p',slip.classification.toUpperCase()+' service payment');
 group('Earnings',slip.lines,{regular:slip.classification?'Service pay':'Regular pay after leave deductions',midyear:'Midyear bonus',year_end:'Year-end bonus',cash_gift:'Cash gift',overtime:'Overtime',premium:slip.classification?'Contract premium':'Holiday and rest day premium',night:'Night differential',allowance:'Allowance',supplement:'Additional earnings',thirteenth:'13th-month pay',gross:'Gross pay'});
 group('Included in additional earnings',slip.awards,Object.fromEntries(Object.keys(slip.awards).map(k=>[k,k.replaceAll('_',' ')])));
 group('Deductions and adjustments',slip.lines,{gsis:'GSIS',gsis_loan:'GSIS loans',business_tax:'Business tax',contract_income_tax:'Contract income tax',sss:'SSS',philhealth:'PhilHealth',pagibig:'Pag-IBIG',withholding:'Tax withheld (negative is a refund)',deduction:'Other deductions',retro:'Prior-period adjustment added to net'});
 group('Employer contributions',slip.lines,{employer_gsis:'GSIS',employer_sss:'SSS',employer_ec:'Employees’ compensation',employer_philhealth:'PhilHealth',employer_pagibig:'Pag-IBIG',employer_total:'Total paid by employer'});
 if(slip.lines.salary_loss)add('p','Leave deduction already included in regular pay · '+money(slip.lines.salary_loss));
 for(const loan of slip.loans||[])group('Loan '+loan.reference,loan,{balance:'Opening balance',paid:'Collected',deferred:'Deferred',remaining:'Remaining'});
 if(slip.annual)group('Annual reconciliation',slip.annual,{earned:'Basic pay earned',entitlement:'13th-month entitlement',paid:'Already paid',income:'Annual taxable income',tax:'Annual tax',withheld:'Earlier withholding',withholding:'Final withholding or refund'});
}
async function loadPage(n){
 const current=++session;
 try{
 const res=await fetch(@json(url('/api/v1/me/slips'))+'?page='+n,{headers:{Authorization:'Bearer '+token},cache:'no-store'});
 if(!res.ok)throw Error('Unable to load payslips. Check your employee token.');
 const result=await res.json();
 if(current!==session)return;
 if(!result.slips.length)throw Error('No payslips available.');
 data=result;page=n;el('login').hidden=true;el('account').hidden=false;
 el('period').replaceChildren(...data.slips.map(s=>new Option(s.starts+' – '+s.ends)));
 el('previous').disabled=page===1;el('older').disabled=!data.more;render();
 }catch(error){if(current===session){clearAccount();el('error').textContent=error.message}}
}
el('login').onsubmit=e=>{e.preventDefault();token=el('token').value.trim();el('token').value='';el('error').textContent='';loadPage(1)};
el('period').onchange=render;
el('logout').onclick=clearAccount;
el('previous').onclick=()=>loadPage(page-1);
el('older').onclick=()=>loadPage(page+1);
window.addEventListener('pagehide',clearAccount);
</script>
</html>
