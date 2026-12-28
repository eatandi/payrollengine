(() => {
'use strict'
const root = document.querySelector('#pr')
const find = selector => root.querySelector(selector)
const content = find('#pr-content'), dialog = find('dialog'), form = find('form'), status = find('[role=status]')
const tabs = ['Pay runs','Salary schedules','Employees & deductions','GSIS loans','Approvals & bank','Agency settings','Statutory reports']
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))
const php = value => ((value || 0)/100).toLocaleString('en-PH',{style:'currency',currency:'PHP'})
const decimal = v => (v/100).toFixed(2)
const button = (action,label,id='',primary=false) => `<button type="button" class="${primary?'primary':''}" data-do="${action}" data-id="${esc(id)}">${esc(label)}</button>`
const table = (heads,body) => `<div class="scroll"><table><thead><tr>${heads.map(h=>`<th>${h}</th>`).join('')}</tr></thead><tbody>${body}</tbody></table></div>`
const label = (key,text,value='',type='text',more='required') => `<label>${text}<input type="${type}" name="${key}" value="${esc(value)}" ${more}></label>`
const num = (key,text,value=0,min=0,max=100000) => label(key,text,value,'number',`required min="${min}" max="${max}"`)
const money = (key,text,value=0,optional=false) => label(key,text,value==null?'':decimal(value),'number',`${optional?'':'required'} min="0" step="0.01"`)
const select = (key,title,items,current) => `<label>${title}<select required name="${key}">${Object.entries(items).map(([k,v])=>`<option value="${esc(k)}" ${String(current)===k?'selected':''}>${esc(v)}</option>`).join('')}</select></label>`
const grid = html => `<div class="gridx">${html}</div>`
const stat = (title,value) => `<div class="stat"><small>${title}</small><b>${esc(value)}</b></div>`
const name = p => `${esc(p.last_name)}, ${esc(p.first_name)}<small>${esc(p.employee_no)} · ${esc(p.employment_type.toUpperCase())}</small>`
const contract = p => ['jo','cos'].includes(p.employment_type)
const freq = {monthly:'Monthly','semi-monthly':'Semi-monthly',biweekly:'Every two weeks'}
let data, tab=0, submit, busy=false, period={}, preview, options={}, search=''
const val = (k,scope=form) => scope.querySelector(`[name="${k}"]`).value
const cents = (k,scope=form) => Math.round(Number(val(k,scope))*100)
const person = id => data.people.find(p=>p.id===Number(id))
const error = () => (dialog.open?dialog:root).querySelector('[role=alert]')
async function api(action,payload={},file) {
    const response=await fetch(root.dataset.url+'/'+action,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':root.dataset.token},body:JSON.stringify(payload)})
    if(!response.ok) throw Error((await response.json().catch(()=>({}))).message || 'Request failed. Refresh your session and check run history.')
    if(!file) return response.json()
    const a=document.createElement('a')
    a.href=URL.createObjectURL(await response.blob())
    a.download=file
    a.click()
    setTimeout(()=>URL.revokeObjectURL(a.href),5000)
}
async function work(fn) {
    if(busy) return
    busy=true
    error().textContent=''
    status.textContent='Working…'
    root.setAttribute('aria-busy','true')
    try {await fn()} catch(e) {
        error().textContent=e.message
        error().scrollIntoView({block:'nearest'})
    } finally {busy=false;root.removeAttribute('aria-busy');status.textContent=''}
}
function modal(title,html,save,callback) {
    find('#pr-title').textContent=title
    form.innerHTML=html+(save?`<div class="actions foot"><button class="primary">${save}</button>${button('cancel','Cancel')}</div>`:'')
    submit=callback
    dialog.showModal()
    dialog.scrollTop=0
}
async function refresh(next=tab) {
    data=await api('load')
    report=null
    dialog.close()
    render(next)
}
function render(next) {
    tab=next
    find('nav').innerHTML=tabs.map((t,i)=>`<button data-do="tab" data-id="${i}" aria-selected="${tab===i}">${t}</button>`).join('')
    const ready=data.people.filter(p=>p.profile?.type===p.employment_type).length
    const last=data.runs[0], schedule=data.schedules[0]
    if(tab===4)return workflowView()
    if(tab===5)return settings()
    if(tab===6)return reporting()
    if(tab===0) {
        content.innerHTML=grid(stat('Active or on leave',data.people.length)+stat('Pay profiles ready',ready+' / '+data.people.length)+stat('Latest calendar',freq[schedule?.frequency]||'Not set')+stat('Last net payroll',last?php(last.net):'—'))+
        `<section class="box"><div class="bar"><h2>Posted payroll</h2><span class="tag">${data.runs.length} runs</span></div>`+
        (!last?`<div class="blank"><h2>${!schedule?'Set up your salary schedule':ready<data.people.length?'Finish employee setup':'Ready for your first pay run'}</h2><p>${!schedule?'Choose national rates or enter an approved LGU or agency schedule.':ready<data.people.length?'Assign grades, contract rates, deductions and loans.':'Resolve flags and lock attendance in BMS before calculating.'}</p>${!schedule?button('schedule','Add salary schedule','',true):ready<data.people.length?button('tab','Configure employees',2,true):button('new','Prepare payroll','',true)}</div>`:
        table(['Pay period','Net pay','Status',''],data.runs.map(r=>`<tr><td>${r.starts} – ${r.ends}</td><td>${php(r.net)}</td><td><span class="tag">Posted</span></td><td class="actions">${button('history','View',r.id)+button('pdf','Payslips PDF',r.id)+button('register','Register CSV',r.id)+button('filing','Draft filing XLSX',r.ends.slice(0,7))}</td></tr>`).join('')))+'</section>'
    } else if(tab===1) {
        content.innerHTML=`<section class="box"><div class="bar"><h2>Salary schedules</h2>${button('schedule','Add schedule','',true)}</div><p>Each new schedule takes effect on its start date. Posted periods stay unchanged.</p>${data.schedules.map((s,i)=>`<details ${i===0?'open':''}><summary>${s.effective} · ${esc(s.source)} · ${freq[s.frequency]} · ${esc(s.authority)}</summary>${button('copy','Copy to new schedule',i)}${rateTable(s.rates)}</details>`).join('')}</section>`
    } else {
        content.innerHTML=`<section class="box"><div class="bar"><h2>${tabs[tab]}</h2>${label('search','Find employee',search,'search','placeholder="Name or employee no."')}</div><p>${tab===2?'Active employees and staff on leave. Open a profile to edit pay and recurring deductions.':'Installments are collected at month close. Edit a salaried employee to manage billed loans.'}</p><div id="pr-list"></div></section>`
        list()
    }
}
function list(){
    const rows=data.people.filter(p=>(tab===2||!contract(p)) && [p.first_name,p.last_name,p.employee_no].join(' ').toLowerCase().includes(search.toLowerCase()))
    find('#pr-list').innerHTML=table(tab===2?['Employee','Pay basis','Deductions','Setup','']:['Employee','Loan reference','Installment','Outstanding',''],rows.map(p=>{
        const v=p.profile,ok=v?.type===p.employment_type
        const loans=v?.loans||[]
        return `<tr><td>${name(p)}</td>`+(tab===2?`<td>${!ok?'—':v.basis?php(v.rate)+' / '+v.basis:'SG '+v.grade+' • Step '+v.step}</td><td>${v?.deductions.length||0} recurring</td><td><span class="tag ${ok?'':'warn'}">${ok?'Ready':'Needs setup'}</span></td>`:['reference','due','balance'].map(k=>`<td>${loans.map(l=>k==='reference'?esc(l[k]):php(l[k])).join('<br>')||'—'}</td>`).join(''))+`<td>${button('edit',ok?'Edit':'Set up',p.id)}</td></tr>`
    }).join('')||'<tr><td colspan="5">No matching employees</td></tr>')
}
const steps=Array.from({length:8},(_,i)=>'Step '+(i+1))
function rateTable(rates) {
    return table(['Grade',...steps],Object.entries(rates).map(([g,row])=>`<tr><td>SG ${g}</td>${row.map(x=>`<td>${php(x)}</td>`).join('')}</tr>`).join(''))
}
function gradeRow(g=1,values=[]) {
    return `<tr><td>${num('grade','',g,1,33)}</td>${steps.map((s,i)=>`<td>${money('rate'+i,'',values[i]??null,i>0)}</td>`).join('')}<td>${button('remove','Remove')}</td></tr>`
}
function schedule(copy) {
    modal('Add salary schedule',grid(select('source','Schedule',{ 'national-2026':'National • 2026',lgu:'LGU approved',agency:'Agency provided'},copy?.source)+label('effective','Effective from',copy?'':root.dataset.date.slice(0,4)+'-01-01','date')+select('frequency','Pay calendar',freq,copy?.frequency))+
    `<fieldset id="pr-custom">${grid(label('authority','Approval or issuance',copy?.authority)+money('cap','LGU premium cap (%)',copy?.premiumCap||0))}<p>Enter monthly pesos, starting with step 1. Leave unused trailing steps blank.</p>${table(['Grade',...steps,''],Object.entries(copy?.rates||{1:[]}).map(([g,r])=>gradeRow(g,r)).join(''))}${button('grade','Add grade')}</fieldset><div id="pr-national"><p>DBM NBC 601, Annex A · Monthly rates</p>${rateTable(data.national)}</div>`,'Save schedule',async()=>{
        const rates={},source=val('source')
        if(source!=='national-2026') for(const row of form.querySelectorAll('#pr-custom tbody tr')) {
            const g=val('grade',row)
            if(rates[g]) throw Error('Each grade must be unique.')
            rates[g]=[]
            steps.forEach((_,i)=>{
                if(val('rate'+i,row)!==''){
                    if(rates[g].length!==i) throw Error('Fill steps in order.')
                    rates[g].push(cents('rate'+i,row))
                }
            })
        }
        await api('schedule',{source,effective:val('effective'),frequency:val('frequency'),authority:val('authority'),cap:cents('cap'),rates})
        await refresh(1)
    })
    const update=()=>{
        const national=val('source')==='national-2026'
        find('#pr-custom').hidden=find('#pr-custom').disabled=national
        find('#pr-national').hidden=!national
        form.elements.cap.parentElement.hidden=val('source')!=='lgu'
    }
    form.elements.source.onchange=update
    update()
}
function item(type,v={}){
    return `<div class="item">${type==='loan'?label('reference','Loan reference',v.reference)+money('due','Installment',v.due)+money('balance','Balance',v.balance):
    label('name','Deduction name',v.name)+money('amount','Amount',v.amount)+select('when','Collect',{each:'Every run',close:'Month close'},v.when)}${button('remove','Remove')}</div>`
}
function edit(p){
    const c=contract(p),v=p.profile?.type===p.employment_type?p.profile:{}
    const rates=data.schedules[0]?.rates
    if(!c&&!rates) throw Error('Create a salary schedule first.')
    const fields=c?select('basis','Contract basis',{daily:'Daily',hourly:'Hourly',output:'Per output'},v.basis)+money('rate','Rate per unit',v.rate)+money('premium','Premium (%)',v.premium)+money('income','Income tax (%)',v.income)+money('business','Business tax (%)',v.business):
        select('grade','Salary grade',{'':'Select grade',...Object.fromEntries(Object.keys(rates).map(g=>['g'+g,'SG '+g]))},v.grade?'g'+v.grade:'')+select('step','Step',{})+money('allowance','Allowance per run',v.allowance)+money('exempt','Exempt portion',v.exempt)
    modal('Pay profile',name(p)+`<p>${c?'Use approved contract terms.':'Regular GSIS coverage · Grades from '+data.schedules[0].effective}</p>`+grid(num('day','Workday minutes',v.day||480,1,1440)+fields)+
        `<h2>Recurring deductions</h2><p>Enter additional deductions only. Payroll calculates statutory contributions separately.</p><div id="pr-deductions">${(v.deductions||[]).map(x=>item('deduction',x)).join('')}</div>${button('deduction','Add deduction')}`+
        (c?'':`<hr style="margin:18px 0"><h2>GSIS loans</h2><p>Order by billing priority. Outstanding balances decrease on posting.</p><div id="pr-loans">${(v.loans||[]).map(x=>item('loan',x)).join('')}</div>${button('loan','Add loan')}`),'Save profile',async()=>{
            const payload={id:p.id,revision:p.revision,day:+val('day'),deductions:Array.from(form.querySelectorAll('#pr-deductions .item'),r=>({name:val('name',r),amount:cents('amount',r),when:val('when',r)}))}
            if(c) Object.assign(payload,{basis:val('basis'),rate:cents('rate'),premium:cents('premium'),income:cents('income'),business:cents('business')})
            else Object.assign(payload,{grade:+val('grade').slice(1),step:+val('step'),allowance:cents('allowance'),exempt:cents('exempt'),loans:Array.from(form.querySelectorAll('#pr-loans .item'),r=>({reference:val('reference',r),due:cents('due',r),balance:cents('balance',r)}))})
            await api('profile',payload)
            await refresh()
        })
    if(!c) {
        const update=()=>form.elements.step.innerHTML=(rates[val('grade').slice(1)]||[]).map((x,i)=>`<option value="${i+1}" ${v.step===i+1?'selected':''}>${i+1} · ${php(x)}</option>`).join('')
        form.elements.grade.onchange=update
        update()
    }
}
let checks
function attendance(id){
    if(!checks) return 'Unchecked'
    const day=checks[id]
    if(!day) return 'Missing DTR'
    const issues=[]
    if(!day.locked) issues.push('Unlocked')
    if(day.flags) issues.push(day.flags+' open flags')
    if(day.missing) issues.push(day.missing+' missing days')
    if(day.unresolved) issues.push(day.unresolved+' unresolved')
    const pending=day.excused.filter(date=>!options[id]?.days?.[date]?.treatment)
    if(pending.length) issues.push(pending.length+' excused to review')
    return issues.length?issues.join(' · '):'Locked'
}
function prepare(){
    find('nav').querySelectorAll('button').forEach(el=>el.setAttribute('aria-selected','false'))
    const calendar=data.schedules.find(s=>s.effective<=period.starts)
    content.innerHTML=`<div class="box"><div class="bar"><h2>Prepare payroll</h2>${button('tab','Back to runs',0)}</div>
    <p>Use locked attendance. Monthly covers the full month, semi-monthly uses days 1–15 or 16–end, and biweekly covers 14 days.</p>
    ${grid(label('starts','Start date',period.starts,'date')+label('ends','End date',period.ends,'date'))}
    <p id="pr-calendar">${calendar?freq[calendar.frequency]+' · '+esc(calendar.authority):'Choose dates covered by a schedule.'}</p></div>
    <div class="box"><div class="bar"><h2>Period entries</h2><div class="actions">${button('attendance','Check attendance')+button('preview','Calculate preview','',true)}</div></div>
    <p>Use the profile workday on non-rest days unless overridden. Enter excused days, leave credits, approved overtime, bonuses and output units here. Confirm annual balances at December close.</p>${table(['Employee','Workday','Attendance','Period entries',''],data.people.filter(p=>!p.date_hired||p.date_hired<=period.ends).map(p=>`<tr><td>${name(p)}</td><td>${p.profile?.day||'—'} min</td><td>${attendance(p.id)}</td><td>${!p.profile?'Missing profile':options[p.id]?'Entered':'Defaults'}</td><td>${button('options','Review inputs',p.id)}</td></tr>`).join(''))}</div>`
    for(const k of ['starts','ends']) content.querySelector(`[name="${k}"]`).onchange=e=>{
        if(Object.keys(options).length && !confirm('Clear period entries and change dates?')) {e.target.value=period[k];return}
        period[k]=e.target.value
        options={}
        checks=null
        prepare()
    }
}
function day(date='',v={}){
    return `<div class="item">${label('date','Work date',date,'date',`required min="${esc(period.starts)}" max="${esc(period.ends)}"`)+shiftMinutes(v)+num('ot','Approved OT min',v.ot,0,1440)+select('treatment','Excused day',{'':'Use DTR',paid_leave:'Paid leave',absent:'Unpaid'},v.treatment)+button('remove','Remove')}</div>`
}
function shiftMinutes(v){return label('minutes','Shift min',v.minutes,'number','min="1" max="1440" placeholder="Default"')}
function inputs(p){
    if(!p.profile) throw Error('Finish employee setup before entering period items.')
    const v=options[p.id]||{},c=contract(p),b=v.bonus
    const bases=['gsis','philhealth','pagibig'],year=['basic','taxable','withheld','benefits']
    modal('Period entries',name(p)+grid(money('otPay','Approved OT pay',v.otPay)+(c?(p.profile.basis==='output'?num('units','Approved units',v.units,1):''):num('leave','Leave credits (min)',v.leave)))+
        `<h2>Daily exceptions</h2><p>One row per date. Select paid or unpaid for each excused day.</p><div id="pr-days">${Object.entries({...Object.fromEntries((checks?.[p.id]?.excused||[]).map(d=>[d,{}])),...v.days}).map(([k,x])=>day(k,x)).join('')}</div>${button('day','Add day')}`+
        (c?'':`<details ${b?'open':''}><summary>Bonus and cash gift</summary>${grid(select('bonus','Approved award',{'':'None',midyear:'Midyear • satisfactory rating confirmed',year_end:'Year-end and cash gift'},b?.kind)+num('months','Service months',b?.service_months,0,10)+money('salary','Cutoff salary',b?.cutoff_salary))}<p>Saving an award confirms active employment at cutoff.</p></details>
        <details><summary>Month-close contribution bases</summary><p>Blank fields use the monthly grade salary.</p>${grid(bases.map(k=>money(k,k.toUpperCase(),v[k]??null,true)).join(''))}</details>
        ${period.ends.slice(5,7)==='12'?`<details open><summary>External annual balances</summary>${grid(year.map(k=>money(k,k,v.annual?.[k])).join('')+select('confirm','Balances reviewed',{'':'Unconfirmed',yes:'Confirmed'},v.annual?'yes':''))}</details>`:''}`),'Apply to this run',()=>{
            const result={otPay:cents('otPay'),days:{}}
            for(const r of form.querySelectorAll('#pr-days .item')){
                const date=val('date',r)
                if(result.days[date]) throw Error('Duplicate work date.')
                const entry={ot:+val('ot',r)}
                if(val('minutes',r)) entry.minutes=+val('minutes',r)
                if(val('treatment',r)) entry.treatment=val('treatment',r)
                result.days[date]=entry
            }
            if(form.elements.units) result.units=+val('units')
            if(!c) {
                result.leave=+val('leave')
                for(const k of bases) if(val(k)) result[k]=cents(k)
                if(val('bonus')){
                    result.bonus={kind:val('bonus'),active:true,service_months:+val('months'),cutoff_salary:cents('salary')}
                    if(val('bonus')==='midyear') result.bonus.satisfactory=true
                }
                if(form.elements.confirm && val('confirm')) result.annual=Object.fromEntries(year.map(k=>[k,cents(k)]))
            }
            options[p.id]=result
            dialog.close()
            prepare()
        })
}
function show(run,posted=false,task=null){
    preview=run
    const t=run.totals
    content.innerHTML=`<div class="bar"><h2>${posted?'Posted':'Review'} · ${run.starts} – ${run.ends}</h2><div class="actions">${task?'':posted?button('tab','Back to runs',0)+button('pdf','All payslips PDF',run.id):button('back','Edit inputs')+button('submit','Submit for approval','',true)}</div></div>`+
        grid(stat('Employees',run.count)+stat('Gross',php(t.gross))+stat('Statutory',php(t.statutory))+stat('Deductions & loans',php((t.deduction||0)+(t.gsis_loan||0)))+stat('Net pay',php(t.net)))+
        table(['Employee','Gross','Statutory','Other','GSIS loan','Net pay',''],run.slips.map(({input,lines:l},i)=>`<tr><td>${esc(run.review?.[input.employee]?.name)}<small>${esc(input.employee)}</small></td>${['gross','statutory','deduction','gsis_loan','net'].map(k=>`<td class="num">${php(l[k])}</td>`).join('')}<td>${button('detail','Breakdown',i)+(posted&&run.id?button('single','PDF',i):'')}</td></tr>`).join(''))
}
function detail(i){
    const {input,lines,loans=[]}=preview.slips[i]
    const review=preview.review?.[input.employee]
    modal('Payroll breakdown',`<p>${esc(review?.name)} · ${esc(input.employee)} · ${input.minutes} credited minutes · ${input.overtime_minutes} OT minutes</p>`+
        table(['Pay item','Amount'],Object.entries(lines).filter(([k,v])=>v||k==='net').map(([k,v])=>`<tr><td>${esc(k.replaceAll('_',' '))}</td><td>${php(v)}</td></tr>`).join(''))+
        (review?.deductions.length?table(['Deduction','Amount'],review.deductions.map(x=>`<tr><td>${esc(x.name)}</td><td>${php(x.amount)}</td></tr>`).join('')):'')+
        (loans.length?table(['Loan','Paid','Deferred','Remaining'],loans.map(l=>`<tr><td>${esc(l.reference)}</td><td>${php(l.paid)}</td><td>${php(l.deferred)}</td><td>${php(l.remaining)}</td></tr>`).join('')):'')+
        table(['DTR','State','Scheduled min','Lost min','OT min'],(input.attendance||[]).map(d=>`<tr><td>${esc(d.work_date)}</td><td>${esc(d.state)}</td><td>${d.scheduled_min}</td><td>${d.state==='absent'?d.scheduled_min:d.combined_min}</td><td>${d.approved_ot_min}</td></tr>`).join('')))
}

const states={review:'Awaiting review',pending:'Awaiting approval',approved:'Ready for finance',exported:'Awaiting bank confirmation',paid:'Paid',returned:'Returned',withdrawn:'Withdrawn'}
const officer=id=>esc(data.users[id]||'Admin #'+id)
const assigned=r=>({review:r.reviewer,pending:r.approver,approved:r.finance,exported:r.finance})[r.state]
const taskFor=id=>data.queue.find(r=>r.id===id)
function workflowView(){
    const list=data.queue
    const mine=list.filter(r=>assigned(r)===data.actor)
    const unsettled=list.filter(r=>['approved','exported'].includes(r.state))
    content.innerHTML=grid(stat('Assigned to me',mine.length)+stat('Under review',list.filter(r=>['review','pending'].includes(r.state)).length)+stat('Awaiting credit',php(unsettled.reduce((n,r)=>n+r.net,0))))+
        `<section class="box"><div class="bar"><h2>Approvals and disbursement</h2>${button('tab','Agency settings',5)}</div>
        <p>Open a request to review pay, check bank destinations and see who acted on it.</p>${table(['Period','Prepared by','Net pay','Status','Next officer',''],list.map(r=>`<tr><td>${r.starts} – ${r.ends}</td><td>${officer(r.maker)}</td><td>${php(r.net)}</td><td><span class="tag">${states[r.state]}</span></td><td>${assigned(r)?officer(assigned(r)):'—'}</td><td>${button('inspect','Open',r.id,assigned(r)===data.actor)}</td></tr>`).join('')||'<tr><td colspan="6">No payroll requests yet.</td></tr>')}</section>`
}
function settings(){
    const p=data.policy,t=p?.template
    const canChange=!p||!data.users[p.approver]||data.actor===p.approver
    content.innerHTML=`<section class="box"><div class="bar"><h2>Approval chain</h2>${canChange?button('policy','Configure workflow','',true):'<small>Managed by the final approver</small>'}</div>
    <p>${Object.keys(data.users).length} active client admins. Direct approval needs three people. Independent review needs four.</p>
    <p>${p?'Preparer → '+(p.reviewer?officer(p.reviewer)+' (review) → ':'')+officer(p.approver)+' (approval) → '+officer(p.finance)+' (finance)':'Choose a separate approver and finance officer. Agencies may also require independent review.'}</p>
    <p>LandBank · ${t?esc(t.sheet)+' · Rows '+t.start+'–'+t.last+' · Account '+t.account+' · Holder '+t.holder+' · Amount '+t.amount:'No workbook configured'}</p></section>
    <section class="box"><div class="bar"><h2>Statutory and bank directory</h2>${button('directory','Office registration',0)}</div><p>Confirm employee identifiers and LandBank payroll accounts before submission. Previously saved numbers are masked.</p>
    ${table(['Employee','TIN','GSIS','PhilHealth','Pag-IBIG','LandBank',''],data.people.map(person=>{
        const row=data.directory[person.id]||{}
        return `<tr><td>${name(person)}</td>${['tin','gsis','pin','mid','account'].map(k=>`<td>${esc(row[k]||'—')}</td>`).join('')}<td>${button('directory','Update',person.id)}</td></tr>`
    }).join(''))}</section>`
}
function policy(){
    const p=data.policy||{},t=p.template||{},admins=Object.fromEntries(Object.entries(data.users).map(([id,v])=>['u'+id,v]))
    const choice=(key,title,empty)=>select(key,title,{'':empty,...admins},p[key]?'u'+p[key]:'')
    modal('Agency workflow',`<p>Every step requires a different active admin. New assignments apply to future requests only.</p>`+
        grid(select('chain','Approval path',{short:'Direct approval',long:'Review then approval'},p.reviewer?'long':'short')+
            choice('reviewer','Reviewer','Select reviewer')+choice('approver','Final approver','Select approver')+choice('finance','Finance release','Select finance'))+
        `<h2>LandBank payroll template</h2><p>Use a blank, bank-issued XLSX up to 1 MB. Map empty columns for one payment per row. Leave the file blank to retain existing settings.</p>
        ${label('file','Blank workbook','','file','accept=".xlsx"')}
        <fieldset hidden disabled id="pr-map">${grid(label('sheet','Worksheet',t.sheet)+num('start','First data row',t.start||2,1)+num('last','Last data row',t.last||100,1)+['account','holder','amount','code'].map((key,i)=>label(key,['Account column','Holder column','Net pay column','Employee code (optional)'][i],t[key]||'','text',i===3?'':'required')).join(''))}</fieldset>`,
        'Save settings',async()=>{
            const payload={revision:p.revision||0,reviewer:val('chain')==='long'?+val('reviewer').slice(1):null,approver:+val('approver').slice(1),finance:+val('finance').slice(1)}
            const file=form.elements.file.files[0]
            if(file){
                if(file.size>1048576) throw Error('Workbook exceeds 1 MB.')
                payload.file=await new Promise((resolve,reject)=>{
                    const reader=new FileReader()
                    reader.onload=()=>resolve(reader.result.split(',')[1])
                    reader.onerror=()=>reject(Error('Cannot open file.'))
                    reader.readAsDataURL(file)
                })
                Object.assign(payload,{sheet:val('sheet'),start:+val('start'),last:+val('last')})
                for(const k of ['account','holder','amount','code'])payload[k]=val(k).trim().toUpperCase()
            }
            await api('policy',payload)
            await refresh(5)
        })
    const update=()=>{
        form.elements.reviewer.disabled=form.elements.reviewer.parentElement.hidden=val('chain')!=='long'
        find('#pr-map').disabled=find('#pr-map').hidden=!form.elements.file.files.length
    }
    form.elements.chain.onchange=form.elements.file.onchange=update
    update()
}
function directory(id){
    const record=data.directory[id]||{},p=person(id)
    const fields=p?{tin:'TIN',gsis:'GSIS BP number',pin:'PhilHealth PIN',mid:'Pag-IBIG MID'}:{tin:'TIN and branch',gsis:'GSIS employer ID',pen:'PhilHealth PEN',hdmf:'Pag-IBIG employer ID',address:'Registered address'}
    modal(p?'Employee identifiers':'Office registration',(p?name(p):'')+`<p>Enter only fields that need updating. Blank fields keep the saved values.</p>`+
        grid(Object.entries(fields).map(([k,v])=>label(k,v,'','text',`placeholder="${esc(record[k])}"`)).join(''))+
        (p?`<h2>LandBank payroll account</h2><p>${esc(record.holder||'')} ${esc(record.account||'')} · Verify enrollment and enter both fields to change the destination.</p>${grid(label('holder','Account holder','','text','autocomplete="off"')+label('account','Account number','','text','autocomplete="off" inputmode="numeric"')+label('repeat','Confirm number','','text','autocomplete="off"'))}`:''),
        'Save identifiers',async()=>{
            const payload={employee:+id,revision:record.revision||0}
            for(const k of Object.keys(fields)) if(val(k))payload[k]=val(k)
            if(p&&(val('account')||val('holder')||val('repeat'))){
                if(val('account')!==val('repeat')) throw Error('Account numbers do not match.')
                Object.assign(payload,{bank:'LANDBANK',account:val('account'),holder:val('holder')})
            }
            await api('directory',payload)
            await refresh(5)
        })
}
let report
function reporting(){
    const month=report?.month||data.runs[0]?.ends.slice(0,7)||root.dataset.date.slice(0,7)
    content.innerHTML=`<div class="box"><div class="bar"><h2>Statutory reporting</h2>${button('directory','Office registration',0)}</div><p>Uses posted periods ending in the selected month, including corrections. Reconcile drafts with official returns. Submission and payment take place outside BMS.</p><div class="item">${label('month','Coverage',month,'month')+button('report','Review month','',true)}</div></div>`
    if(!report)return
    content.innerHTML+=grid(Object.entries(report.totals).map(([k,v])=>stat(k==='JO and COS'?'JO/COS taxes':k,php(v))).join(''))+
        `<div class="box"><div class="bar"><h2>${month} · ${report.issues.length} exceptions</h2>${button('filing','Download draft XLSX',month)}</div><p>Includes GSIS contributions and loans, PhilHealth, Pag-IBIG, BIR monthly and annual worksheets, JO/COS and source periods.</p>
        ${report.issues.map(v=>`<p>${esc(v)}</p>`).join('')}</div><div class="box"><div class="bar"><h2>Filing receipts</h2>${!report.issues.length?button('receipt','Record receipt'):button('tab','Review directory',5)}</div>${table(['Agency','Reference','Recorded by','Recorded on','Report'],report.receipts.map(x=>`<tr><td>${esc(x.agency)}</td><td>${esc(x.reference)}</td><td>${officer(x.actor)}</td><td>${esc(x.created_at)}</td><td>${x.fingerprint===report.fingerprint?'Current':'Changed · review'}</td></tr>`).join('')||'<tr><td colspan="5">No receipts recorded.</td></tr>')}</div>`
    find('[name="month"]').onchange=()=>{const value=val('month',content);report=null;reporting();find('[name="month"]').value=value}
}
function receipt(){
    modal('Record external filing',grid(select('agency','Agency',{BIR:'BIR',GSIS:'GSIS',PhilHealth:'PhilHealth','Pag-IBIG':'Pag-IBIG'})+label('reference','Confirmation reference')),'Record receipt',async()=>{
        report=await api('receipt',{agency:val('agency'),reference:val('reference'),month:report.month,fingerprint:report.fingerprint})
        dialog.close()
        reporting()
    })
}
async function inspect(id){
    const task=taskFor(id),result=await api('inspect',{id})
    show(result.preview,!!task.run_id,task)
    const mine=assigned(task)===data.actor
    let controls=button('tab','Back to approvals',4)
    if(result.draft)controls+=button('revise','Revise and recalculate',id,true)
    if(['review','pending'].includes(task.state)){
        if(task.maker===data.actor)controls+=button('withdraw','Withdraw',id)
        if(mine)controls+=button('return','Return for changes',id)+(task.state==='review'?button('review','Forward to approver',id,true):button('approve','Approve and post',id,true))
    }
    if(mine&&['approved','exported'].includes(task.state)){
        controls+=button('bank',task.state==='approved'?'Export LandBank XLSX':'Download same batch',id)
        if(task.state==='exported') controls+=button('settle','Confirm credit',id,true)
    }
    content.insertAdjacentHTML('afterbegin',`<div class="box"><div class="bar"><h2>${states[task.state]}</h2><div class="actions">${controls}</div></div>
       <p>Prepared by ${officer(task.maker)} ${task.reviewer?' · Reviewer '+officer(task.reviewer):''} · Approver ${officer(task.approver)} · Finance ${officer(task.finance)}</p>
       ${task.state==='exported'?'<p>Check the bank response before confirming. Never upload a batch twice.</p>':''}
       <details><summary>${result.payments.length} LandBank destinations</summary>${table(['Employee','Holder','Account','Net'],result.payments.map(p=>`<tr><td>${esc(p.code)}</td><td>${esc(p.holder)}</td><td>${esc(p.account)}</td><td>${php(p.amount)}</td></tr>`).join(''))}</details>
       <details open><summary>Workflow history</summary>${result.events.map(e=>`<p>${esc(e.created_at)} · ${officer(e.actor)} · ${esc(e.action)} ${esc(e.note)}</p>`).join('')}</details></div>`)
}
function sendBack(id,action){
    modal(action==='return'?'Return to preparer':'Withdraw submission',grid(label('note','Reason')),'Confirm',async()=>{
        await api(action,{id,note:val('note')})
        await refresh(4)
    })
}
async function transition(id,action){
    const msg=action==='review'?'Forward to the final approver?':'Approve this payroll, post the register and apply loan payments?'
    if(confirm(msg)){
        await api(action,{id})
        await refresh(4)
    }
}
function settle(id){
    modal('Confirm LandBank credit',`<p>Only confirm after reconciling every credit against the bank response. Leave partial or rejected batches open for investigation.</p>`+grid(label('reference','Bank confirmation reference')+money('amount','Total credited (PHP)',null)),'Mark fully paid',async()=>{
        await api('settle',{id,reference:val('reference'),amount:cents('amount')})
        await refresh(4)
    })
}
const workflowActions={
    revise:async id=>{
        const {draft}=await api('inspect',{id})
        if(!draft)throw Error('Only the original preparer can revise a returned request.')
        period={starts:draft.starts,ends:draft.ends}
        options=draft.options||{}
        checks=null
        prepare()
    },
    policy,directory,receipt,inspect,settle,
    report:async()=>{report=await api('report',{month:val('month',content)});reporting()},
    return:id=>sendBack(id,'return'),withdraw:id=>sendBack(id,'withdraw'),
    review:id=>transition(id,'review'),approve:id=>transition(id,'approve'),
    pdf:run=>api('payslips',{run},'payslips-'+run+'.pdf'),
    single:i=>api('payslips',{run:preview.id,employee:preview.slips[i].input.employee},'payslip-'+preview.slips[i].input.employee+'.pdf'),
    bank:async id=>{
        if(!confirm('Download the confidential LandBank batch? Verify the workbook before uploading it outside BMS.')) return
        await api('bank',{id},'LandBank-'+id+'.xlsx')
        await refresh(4)
        await inspect(id)
    },
    submit:async()=>{
        if(!data.policy)throw Error('Configure the agency approval path in Settings first.')
        if(!confirm('Submit '+php(preview.totals.net)+' for '+preview.count+' employees? The assigned officers will review the register.')) return
        await api('submit',{...period,options,fingerprint:preview.fingerprint})
        await refresh(4)
    }
}
const actions={
    ...workflowActions,
    tab:id=>render(+id),cancel:()=>dialog.close(),schedule:()=>schedule(),copy:id=>schedule(data.schedules[id]),
    grade:()=>find('#pr-custom tbody').insertAdjacentHTML('beforeend',gradeRow(find('#pr-custom tbody').rows.length+1)),
    remove:(_,el)=>el.closest('.item,tr').remove(),edit:id=>edit(person(id)),
    deduction:()=>find('#pr-deductions').insertAdjacentHTML('beforeend',item('deduction')),
    loan:()=>find('#pr-loans').insertAdjacentHTML('beforeend',item('loan')),
    day:()=>find('#pr-days').insertAdjacentHTML('beforeend',day()),
    new:()=>{
        if(!data?.schedules.length) throw Error('Add a salary schedule first.')
        const month=root.dataset.date.slice(0,7)
        period={starts:month+'-01',ends:new Date(Date.UTC(+month.slice(0,4),+month.slice(5),0)).toISOString().slice(0,10)}
        options={}
        checks=null
        prepare()
    },
    attendance:async()=>{const requested=period.starts+period.ends;const result=await api('attendance',period);if(requested===period.starts+period.ends){checks=result;prepare()}},
    back:prepare,options:id=>inputs(person(id)),detail,
    preview:async()=>show(await api('preview',{...period,options})),
    history:async run=>show({...await api('history',{run}),id:run},true),
    register:run=>api('register',{run},'register-'+run+'.csv'),
    filing:month=>api('filing',{month},'draft-'+month+'.xlsx')
}
root.addEventListener('click',e=>{
    const el=e.target.closest('[data-do]')
    if(el) work(()=>actions[el.dataset.do](el.dataset.id,el))
})
root.addEventListener('input',e=>{if(e.target.name==='search'){search=e.target.value;list()}})
form.onsubmit=e=>{e.preventDefault();e.stopPropagation();if(submit) work(submit)}
work(()=>refresh())
})()
