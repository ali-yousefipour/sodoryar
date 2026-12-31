'use strict';
const $=id=>document.getElementById(id);
const loginView=$('loginView'),invoiceView=$('invoiceView'),loginForm=$('loginForm'),form=$('invoiceForm'),status=$('status');
const state={token:null,review:null,business:null,stage:0,driverType:'taxi',driverFound:false,requestKey:'',preview:null,invoiceSaved:false,catalogReady:false,catalogPromise:null,catalogError:null};
const BUSINESS_CACHE_KEY='sodoryar-business-catalog-v2';
let authGeneration=0,driverRequestId=0,lookupTimer=null,lookupPromise=null,registeringDriver=false;
function identityKey(user){return ['companyId','userId','authVersion'].every(k=>Number.isSafeInteger(user?.[k])&&user[k]>0)?[user.companyId,user.userId,user.authVersion].join(':'):null;}
function currentRequest(generation,token){return generation===authGeneration&&token===state.token;}
function resetAccountView(){authGeneration++;resetDriverFlow();state.business=null;state.catalogReady=false;state.catalogPromise=null;state.catalogError=null;state.preview=null;state.driverFound=false;state.invoiceSaved=false;state.createdInvoiceId=null;state.requestKey='';state.stage=0;state.review=null;invoiceView.hidden=true;form.reset();for(const id of ['branch','terminal','serviceList'])$(id).replaceChildren();$('accountLabel').textContent='';$('preview')?.replaceChildren();resetAppointmentQueue();}
const BUSINESS_CACHE_TTL_MS=2*60*1000;
let challengeId='';
let challengeDifficulty=0;
let proofWorker=null;
let challengeLoadId=0;
let apiPermissionRetry=null;
let queueRows=[],queueBusy=false,queueKeys=new Map();
function resetAppointmentQueue(){
  queueRows=[];queueKeys.clear();queueBusy=false;
  for(const id of ['queueRows','queueBranch'])$(id).replaceChildren();
  $('queuePanel').open=false;$('queueConnection').textContent='';$('queueStatus').textContent='';
  $('queuePanel').querySelectorAll('button').forEach(button=>{button.disabled=false;});
}
async function refreshAppointmentQueue(){
  if(!state.business)return;
  const generation=authGeneration,branch=$('queueBranch').value;
  if(!branch){$('queueStatus').textContent='شعبهٔ مجاز را انتخاب کنید.';return;}
  $('queueRefresh').disabled=true;$('queueStatus').textContent='در حال دریافت صف…';
  try{
    const data=await request('queue',{method:'POST',body:{branchId:branch}});
    if(generation!==authGeneration||branch!==$('queueBranch').value)return;
    queueRows=data.rows||[];$('queueConnection').textContent=`باجه شما: ${data.booth} · ${data.pagerOnline?'پیجر متصل است؛ صدای آن باید فعال شده باشد.':'پیجر متصل نیست؛ صفحه پیجر شعبه را باز کنید.'}`;
    $('queueRows').replaceChildren();
    for(const row of queueRows){
      const card=document.createElement('article'),title=document.createElement('strong');title.textContent=row.queue_number;card.append(title);
      const label=document.createElement('span');label.textContent={waiting:'در انتظار',called:'فراخوان‌شده',serving:'در حال خدمت'}[row.status]||'';card.append(label);
      const actions={waiting:[['call','فراخوان']],called:[['recall','فراخوان دوباره'],['start','شروع خدمت']],serving:[['complete','اتمام خدمت']]}[row.status]||[];
      for(const [op,text] of actions){const button=document.createElement('button');button.type='button';button.textContent=text;button.addEventListener('click',()=>callAppointment(row.id,op));card.append(button);}
      $('queueRows').append(card);
    }
    $('queueStatus').textContent=queueRows.length?`${numberText(queueRows.length)} نوبت فعال`:'صف امروز خالی است.';
  }catch(error){if(generation===authGeneration)$('queueStatus').textContent=error.message;}
  finally{if(generation===authGeneration)$('queueRefresh').disabled=false;}
}
async function callAppointment(id,operation){
  if(queueBusy)return;queueBusy=true;const branch=$('queueBranch').value,generation=authGeneration,key=`${branch}:${id}:${operation}`;
  if(!queueKeys.has(key))queueKeys.set(key,crypto.randomUUID().replaceAll('-',''));
  $('queueStatus').textContent='در حال ثبت عملیات…';$('queuePanel').querySelectorAll('button').forEach(b=>{b.disabled=true;});
  try{
    await request('queue_call',{method:'POST',body:{branchId:branch,appointmentId:id,operation,requestKey:queueKeys.get(key)}});
    if(generation!==authGeneration)return;queueKeys.delete(key);await refreshAppointmentQueue();
  }catch(error){if(generation===authGeneration)$('queueStatus').textContent=error.message;}
  finally{if(generation===authGeneration){queueBusy=false;$('queuePanel').querySelectorAll('button').forEach(b=>{b.disabled=false;});}}
}
$('queuePanel').addEventListener('toggle',()=>{
  if(!$('queuePanel').open||!state.business)return;
  const selected=$('queueBranch').value;$('queueBranch').replaceChildren();
  for(const branch of state.business.branches||[])$('queueBranch').add(new Option(branch.name,String(branch.id)));
  if([...$('queueBranch').options].some(o=>o.value===selected))$('queueBranch').value=selected;
  refreshAppointmentQueue();
});
$('queueRefresh').addEventListener('click',refreshAppointmentQueue);
$('queueBranch').addEventListener('change',refreshAppointmentQueue);
$('queueNext').addEventListener('click',()=>{const next=queueRows.find(r=>r.status==='waiting');if(next)callAppointment(next.id,'call');else $('queueStatus').textContent='نوبت در انتظار وجود ندارد؛ صف را تازه‌سازی کنید.';});

function showStatus(message,error=false,success=false){status.textContent=message||'';status.dataset.error=error?'true':'false';status.dataset.success=success?'true':'false';status.setAttribute('role',error?'alert':'status');status.setAttribute('aria-live',error?'assertive':'polite');}
function showLoginStatus(message,error=false){const el=$('loginStatus');el.textContent=message||'';el.dataset.error=error?'true':'false';el.setAttribute('role',error?'alert':'status');el.setAttribute('aria-live',error?'assertive':'polite');}
function showChallengeStatus(message,error=false){const el=$('challengeText');el.textContent=message;el.setAttribute('role',error?'alert':'status');el.setAttribute('aria-live',error?'assertive':'polite');}
function numberText(value){return new Intl.NumberFormat('fa-IR').format(Number(value||0));}
async function configureWindowsInstaller(){
  const link=$('downloadExtension'),update=$('updateDownload'),manual='https://github.com/ali-yousefipour/sodoryar/releases/latest/download/taxiranico-extension-latest-manual.zip';
  const ua=String(navigator.userAgent||''),platform=String(navigator.userAgentData?.platform||navigator.platform||ua);
  const windows=/windows|win32|win64/i.test(platform)||/Windows NT/i.test(ua);
  if(!windows){link.hidden=true;update.href=manual;return;}
  let bitness='';
  try{const hints=await navigator.userAgentData?.getHighEntropyValues(['architecture','bitness']);bitness=String(hints?.bitness||'');}catch{}
  const is64=bitness==='64'||/WOW64|Win64|x64|amd64|x86_64/i.test(ua);
  const arch=is64?'x64':'x86';
  const url=`https://github.com/ali-yousefipour/sodoryar/releases/latest/download/taxiranico-extension-latest-${arch}.msi`;
  link.href=url;link.textContent=`دانلود نصب‌کننده Windows ${arch==='x64'?'۶۴':'۳۲'} بیتی`;
  link.dataset.arch=arch;update.href=url;
}
let calendarYear=0,calendarMonth=0;
function setInvoiceDate(iso){if(!iso)return;$('invoiceDate').value=iso;$('invoiceDateText').value=SodoryarJalali.formatIso(iso);const ymd=$('invoiceDateText').value.replace(/[۰-۹]/g,c=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).split('/');calendarYear=Number(ymd[0]);calendarMonth=Number(ymd[1]);}
function closeCalendar(){ $('jalaliCalendar').hidden=true;$('calendarToggle').setAttribute('aria-expanded','false'); }
function renderCalendar(){
  $('calendarTitle').textContent=SodoryarJalali.monthTitle(calendarYear,calendarMonth);const grid=$('calendarGrid');grid.replaceChildren();
  for(const name of SodoryarJalali.weekdays){const cell=document.createElement('span');cell.className='weekday';cell.setAttribute('role','columnheader');cell.textContent=name.slice(0,1);cell.title=name;grid.append(cell);}
  const first=SodoryarJalali.toIso(calendarYear,calendarMonth,1),offset=SodoryarJalali.weekdayOffset(first),length=SodoryarJalali.monthLength(calendarYear,calendarMonth),today=SodoryarJalali.todayIso();
  for(let i=0;i<offset;i++){const blank=document.createElement('span');blank.className='calendar-blank';blank.setAttribute('aria-hidden','true');grid.append(blank);}
  for(let day=1;day<=length;day++){const iso=SodoryarJalali.toIso(calendarYear,calendarMonth,day),button=document.createElement('button');button.type='button';button.className='calendar-day';button.setAttribute('role','gridcell');button.textContent=new Intl.NumberFormat('fa-IR').format(day);button.setAttribute('aria-label',`${SodoryarJalali.monthTitle(calendarYear,calendarMonth)} ${new Intl.NumberFormat('fa-IR').format(day)}`);if(iso===$('invoiceDate').value)button.setAttribute('aria-pressed','true');if(iso===today)button.classList.add('is-today');if(today&&iso>today)button.disabled=true;button.addEventListener('click',()=>{setInvoiceDate(iso);closeCalendar();$('invoiceDateText').focus();});grid.append(button);}
}
function moveCalendar(amount){calendarMonth+=amount;if(calendarMonth<1){calendarMonth=12;calendarYear--;}if(calendarMonth>12){calendarMonth=1;calendarYear++;}renderCalendar();}
async function request(op,{method='GET',body=null,token=state.token}={}){
  const generation=authGeneration,activeToken=state.token;
  let result;try{result=await chrome.runtime.sendMessage({type:'SODORYAR_API_REQUEST',op,method,body,token});}catch{result=null;}
  if(!currentRequest(generation,activeToken))throw new Error('نشست درخواست تغییر کرده است.');
  const action={challenge:'دریافت بررسی امنیتی',login:'ورود',logout:'خروج',bootstrap:'دریافت خدمات و شعب',lookup:'بررسی راننده',register_driver:'ثبت راننده',preview:'ساخت پیش‌نمایش',create:'ثبت فاکتور'}[op]||'ارسال درخواست';
  if(result?.networkCode==='TimeoutError')throw new Error(`پاسخ صدوریار هنگام «${action}» بیش از ۱۵ ثانیه طول کشید. اینترنت یا شلوغی سرور را بررسی و دوباره تلاش کنید.`);
  if(!result||result.networkError){const reason=result?.networkCode?` کد خطای Chrome: ${result.networkCode}.`:'';throw new Error(`ارتباط امن با سرور صدوریار هنگام «${action}» برقرار نشد.${reason} اتصال اینترنت و در دسترس بودن taxiranico.ir را بررسی کنید؛ پس از Reload افزونه، صفحهٔ تاکسیرانی و پنل را هم تازه کنید.`);}
  if(result.permissionMissing){const error=new Error('دسترسی افزونه به taxiranico.ir در Chrome فعال نیست. برای ادامه، اجازهٔ اتصال به دامنهٔ صدوریار را بدهید.');error.permissionRequired=true;throw error;}
  const data=result.data;
  if(!data){if(result.status===404)throw new Error('API افزونه هنوز روی صدوریار منتشر نشده است؛ مدیر سامانه باید نسخهٔ سرور و مهاجرت ۰۵۹ را نصب کند.');throw new Error(`پاسخ صدوریار قابل خواندن نیست (HTTP ${result.status})؛ نسخهٔ سرور را بررسی کنید.`);}
  if(result.status===401&&op!=='login'&&op!=='challenge'){await clearToken();showLogin('نشست منقضی شد؛ دوباره وارد صدوریار شوید.');throw new Error('نشست افزونه منقضی شده است.');}
  if(result.status<200||result.status>=300)throw new Error(data.error||`درخواست در صدوریار انجام نشد (HTTP ${result.status}).`);
  return data;
}
async function clearToken(){const token=state.token;state.token=null;resetAccountView();await chrome.runtime.sendMessage({type:'CLEAR_EXTENSION_TOKEN',token});}
function cancelProof(){if(proofWorker){proofWorker.terminate();proofWorker=null;}}
async function loadChallenge(){
  const loadId=++challengeLoadId;cancelProof();challengeId='';challengeDifficulty=0;
  const box=$('challenge'),refresh=$('refreshChallenge'),loginButton=$('loginButton');
  box.setAttribute('aria-busy','true');refresh.disabled=true;loginButton.disabled=true;
  showChallengeStatus('در حال آماده‌سازی بررسی امنیتی…');
  try{
    const c=await request('challenge',{token:null});
    if(!/^[a-f0-9]{64}$/.test(c.challenge)||!Number.isInteger(c.difficulty)||c.difficulty<18||c.difficulty>22)throw new Error('پاسخ امنیتی سرور معتبر نیست؛ نسخهٔ افزونه و صدوریار را هماهنگ کنید.');
    if(loadId!==challengeLoadId)return;
    challengeId=c.challenge;challengeDifficulty=c.difficulty;showChallengeStatus('آمادهٔ ورود؛ پاسخ دستی لازم نیست.');
  }catch(error){if(loadId===challengeLoadId){showChallengeStatus(error.message||'بررسی امنیتی دریافت نشد؛ دوباره تلاش کنید.',true);if(error.permissionRequired)showApiPermissionPrompt(loadChallenge);}}
  finally{if(loadId===challengeLoadId){box.setAttribute('aria-busy','false');refresh.disabled=false;loginButton.disabled=!challengeId;}}
}
function solveProof(challenge,difficulty){
  cancelProof();return new Promise((resolve,reject)=>{
    const worker=new Worker('pow-worker.js');proofWorker=worker;const jobId=crypto.randomUUID();let timer;
    const finish=(callback,value)=>{clearTimeout(timer);worker.terminate();if(proofWorker===worker)proofWorker=null;callback(value);};
    timer=setTimeout(()=>finish(reject,new Error('بررسی امنیتی طول کشید؛ دوباره تلاش کنید.')),60000);
    worker.onmessage=event=>{
      const message=event.data||{};if(message.jobId!==jobId)return;
      if(message.type==='progress'){showChallengeStatus('در حال انجام بررسی امنیتی…');return;}
      if(message.type==='solved'&&/^(0|[1-9][0-9]{0,15})$/.test(String(message.counter))){finish(resolve,String(message.counter));return;}
      if(message.type==='error')finish(reject,new Error(message.message||'بررسی امنیتی انجام نشد.'));
    };
    worker.onerror=()=>finish(reject,new Error('بررسی امنیتی اجرا نشد؛ پنل افزونه را دوباره باز کنید.'));
    worker.postMessage({type:'solve',jobId,challenge,difficulty});
  });
}
function showLogin(message=''){
  if(state.token)state.token=null;resetAccountView();
  loginView.hidden=false;invoiceView.hidden=true;showLoginStatus(message,!!message);$('username').focus();loadChallenge();
}
function showApiPermissionPrompt(){
  apiPermissionRetry=initialize;cancelProof();challengeLoadId++;challengeId='';$('password').value='';
  resetAccountView();loginView.hidden=true;invoiceView.hidden=true;
  $('permissionView').hidden=false;$('grantApiAccess').focus();
}
function renderBranches(){
  const list=state.business.branches||[];$('branchWrap').hidden=!state.business.branchRequired;
  if(state.business.branchRequired){$('branch').replaceChildren(new Option('انتخاب شعبه',''));for(const b of list)$('branch').add(new Option(b.name,String(b.id)));const assigned=String(state.business.defaultBranchId||'');if(list.some(b=>String(b.id)===assigned))$('branch').value=assigned;else if(list.length===1)$('branch').value=String(list[0].id);renderTerminals();}
}
function serviceSearchKey(value){return String(value||'').trim().toLocaleLowerCase('fa').replace(/[ي]/g,'ی').replace(/[ك]/g,'ک');}
function renderServices(selectedIds=[]){
  if(!Array.isArray(selectedIds))selectedIds=[...document.querySelectorAll('input[name="serviceIds"]:checked')].map(input=>input.value);
  const list=$('serviceList'),query=serviceSearchKey($('serviceSearch').value);list.replaceChildren();let visible=0;
  if(!state.catalogReady){const pending=document.createElement('p');pending.className='service-empty';pending.setAttribute('role','status');pending.setAttribute('aria-live','polite');pending.textContent=state.catalogError||'شعب آماده‌اند؛ فهرست خدمات در پس‌زمینه دریافت می‌شود…';list.append(pending);$('serviceCount').textContent='';updateLocalTotal();return;}
  const services=(state.business.services||[]).filter(service=>!state.business.branchRequired||String(service.branch_id)===String($('branch').value));
  for(const service of services){
    const label=document.createElement('label');label.className='service-option';
    const check=document.createElement('input');check.type='checkbox';check.name='serviceIds';check.value=String(service.id);check.checked=selectedIds.includes(String(service.id));check.dataset.price=String(service.price);check.addEventListener('change',updateLocalTotal);
    const title=document.createElement('span');title.textContent=service.title;
    const price=document.createElement('strong');price.textContent=numberText(service.price)+' تومان';
    label.append(check,title,price);const matches=!query||serviceSearchKey(service.title).includes(query);label.hidden=!matches;if(matches)visible++;list.append(label);
  }
  if(!list.children.length){const empty=document.createElement('p');empty.className='service-empty';empty.textContent='خدمتی برای صدور در این شرکت در دسترس نیست.';list.append(empty);}
  else if(!visible){const empty=document.createElement('p');empty.className='service-empty';empty.dataset.searchEmpty='true';empty.textContent='خدمتی با این عبارت پیدا نشد.';list.append(empty);}
  $('serviceCount').textContent=`${numberText(visible)} خدمت از ${numberText(services.length)} خدمت`;
  updateLocalTotal();
}
function renderTerminals(){
  const select=$('terminal');const branch=$('branch').value;select.replaceChildren(new Option('انتخاب کارتخوان',''));
  for(const t of state.business.terminals||[]){if(t.branch_id&&branch&&String(t.branch_id)!==branch)continue;select.add(new Option(`${t.brand} · ${numberText(t.id)}`,String(t.id)));}
}
function updateLocalTotal(){
  const base=[...document.querySelectorAll('input[name="serviceIds"]:checked')].reduce((n,x)=>n+Number(x.dataset.price||0),0);
  const extraTitle=$('extraTitle').value.trim(),extraPrice=Number(SodoryarSourceParser.asciiDigits($('extraPrice').value).replace(/[٬،,]/g,''))||0;
  const total=base+(extraTitle?extraPrice:0);$('serviceTotal').textContent=numberText(total)+' تومان';
  $('paymentAmount').value=$('paymentAmount').dataset.edited==='1'?$('paymentAmount').value:String(total);
}
function collectInput(){
  const code=SodoryarSourceParser.asciiDigits($('nationalCode').value).trim();
  const serviceIds=[...document.querySelectorAll('input[name="serviceIds"]:checked')].map(x=>x.value);
  const extraTitle=$('extraTitle').value.trim(),extraPrice=SodoryarSourceParser.asciiDigits($('extraPrice').value).replaceAll(',','').trim();
  const extras=extraTitle||extraPrice?[{title:extraTitle,price:extraPrice}]:[];
  const noPayment=$('noPayment').checked,allowPartial=noPayment||$('allowPartial').checked;
  const payments=noPayment?[]:[{method:$('paymentMethod').value,amount:SodoryarSourceParser.asciiDigits($('paymentAmount').value).replace(/[٬،,]/g,'').trim(),terminal:$('terminal').value,tracking:SodoryarSourceParser.asciiDigits($('tracking').value).trim(),reference:''}];
  return {driverType:state.driverType,nationalCode:code,driverName:$('driverName').value.trim(),date:$('invoiceDate').value,branchId:$('branch').value||null,serviceIds,extras,payments,allowPartial,approveCredit:false,
    newDriver:{}};
}
function nationalCodeValue(){return SodoryarSourceParser.asciiDigits($('nationalCode').value).trim();}
function resetDriverFlow(){
  driverRequestId++;clearTimeout(lookupTimer);lookupTimer=null;lookupPromise=null;registeringDriver=false;
  const dialog=$('newDriverDialog');if(dialog.open)dialog.close();
  $('newDriverForm').reset();$('newDriverForm').setAttribute('aria-busy','false');$('newDriverStatus').textContent='';$('saveDriver').disabled=false;$('cancelDriver').disabled=false;$('closeDriverDialog').disabled=false;
  $('lookupButton').disabled=false;$('driverStatus').setAttribute('aria-busy','false');
}
function closeDriverDialog(){
  if(registeringDriver)return;
  if($('newDriverDialog').open)$('newDriverDialog').close();
  $('newDriverForm').reset();$('newDriverStatus').textContent='';
  $('nationalCode').focus();
}
function showNewDriver(code,lines){
  const dialog=$('newDriverDialog');if(dialog.open)return;
  $('newDriverForm').reset();$('newDriverCode').value=code;
  $('newDriverHint').textContent=state.driverType==='freight'?'این کد ملی در فهرست رانندگان حمل بار شرکت یافت نشد. اطلاعات را برای ثبت در همین فهرست تکمیل کنید.':'این کد ملی در بانک مرکزی یافت نشد. اطلاعات را برای ثبت در بانک رانندگان تکمیل کنید.';
  const source=state.review?.fields||{};
  if(SodoryarSourceParser.asciiDigits(source.nationalCode||'')===code){
    $('firstName').value=source.firstName||'';$('lastName').value=source.lastName||'';
    // Do not guess the boundary of a multi-part Persian surname.
  }
  const select=$('lineArea');select.replaceChildren(new Option('انتخاب خط (اختیاری)',''));
  for(const line of Array.isArray(lines)?lines:[])if(typeof line==='string'&&line)select.add(new Option(line,line));
  $('newDriverStatus').textContent='';dialog.showModal();$('firstName').focus();
}
function setFoundDriver(driver,registered=false){
  state.driverFound=true;$('driverName').value=[driver.first_name,driver.last_name].join(' ').trim();
  $('driverStatus').textContent=registered?(state.driverType==='freight'?'راننده در فهرست شرکت برای حمل‌ونقل بار ثبت شد.':'راننده در بانک مرکزی و مشتریان شرکت ثبت شد.'):'راننده در صدوریار شناسایی شد.';
  $('driverStatus').dataset.error='false';$('driverStatus').dataset.success='true';
}
function lookupDriver(){
  clearTimeout(lookupTimer);lookupTimer=null;
  const code=nationalCodeValue();
  if(!SodoryarSourceParser.validIranianNationalCode(code)){$('driverStatus').textContent='کد ملی ده‌رقمی معتبر وارد کنید.';$('driverStatus').dataset.error='true';showStatus('');$('nationalCode').focus();return Promise.resolve(false);}
  if(lookupPromise)return lookupPromise;
  if(registeringDriver)return Promise.resolve(false);
  const generation=authGeneration,token=state.token,id=++driverRequestId;
  const current=()=>currentRequest(generation,token)&&id===driverRequestId&&nationalCodeValue()===code;
  state.driverFound=false;$('driverName').value='';
  $('lookupButton').disabled=true;$('driverStatus').setAttribute('aria-busy','true');$('driverStatus').textContent='در حال بررسی کد ملی در صدوریار…';$('driverStatus').dataset.error='false';$('driverStatus').dataset.success='false';showStatus('');
  lookupPromise=(async()=>{
    try{
      const result=await request('lookup',{method:'POST',body:{nationalCode:code,driverType:state.driverType}});
      if(!current())return false;
      if(result.found){setFoundDriver(result.driver);return true;}
      $('driverStatus').textContent='راننده یافت نشد؛ برای ادامه مشخصات او را ثبت کنید.';
      showNewDriver(code,result.lines);return false;
    }catch(error){if(!current())return false;$('driverStatus').textContent=error.message;$('driverStatus').dataset.error='true';showStatus('');if(error.permissionRequired)showApiPermissionPrompt(lookupDriver);return false;}
    finally{if(current()){lookupPromise=null;$('lookupButton').disabled=false;$('driverStatus').setAttribute('aria-busy','false');}}
  })();
  return lookupPromise;
}
$('closeDriverDialog').addEventListener('click',closeDriverDialog);
$('cancelDriver').addEventListener('click',closeDriverDialog);
$('newDriverDialog').addEventListener('cancel',event=>{event.preventDefault();closeDriverDialog();});
$('newDriverForm').addEventListener('submit',async event=>{
  event.preventDefault();if(registeringDriver)return;
  const code=$('newDriverCode').value,generation=authGeneration,token=state.token,id=driverRequestId;
  const current=()=>currentRequest(generation,token)&&id===driverRequestId&&nationalCodeValue()===code&&$('newDriverDialog').open;
  if(!current())return;
  const first=$('firstName').value.trim(),last=$('lastName').value.trim();
  let mobile=SodoryarSourceParser.asciiDigits($('mobile').value).replace(/[\s\-()]/g,'');
  if(/^\+989[0-9]{9}$/.test(mobile))mobile='0'+mobile.slice(3);
  const feedback=$('newDriverStatus');
  if(!first||!last||!/^09[0-9]{9}$/.test(mobile)){feedback.textContent='نام، نام خانوادگی و شماره همراه معتبر (۰۹ و ۱۱ رقم) الزامی است.';feedback.dataset.error='true';return;}
  registeringDriver=true;for(const id of ['saveDriver','cancelDriver','closeDriverDialog'])$(id).disabled=true;
  feedback.textContent='در حال ثبت راننده…';feedback.dataset.error='false';
  $('newDriverForm').setAttribute('aria-busy','true');
  try{
    const result=await request('register_driver',{method:'POST',body:{nationalCode:code,driverType:state.driverType,first_name:first,last_name:last,mobile,line_area:$('lineArea').value}});
    if(!current())return;
    if(!result.found||result.driver?.national_code!==code)throw new Error('ثبت راننده تأیید نشد؛ دوباره تلاش کنید.');
    setFoundDriver(result.driver,!result.duplicate);
    registeringDriver=false;closeDriverDialog();$('nextButton').focus();
  }catch(error){if(!current())return;feedback.textContent=error.message;feedback.dataset.error='true';if(error.permissionRequired)showApiPermissionPrompt(initialize);}
  finally{if(currentRequest(generation,token)&&id===driverRequestId){registeringDriver=false;for(const id of ['saveDriver','cancelDriver','closeDriverDialog'])$(id).disabled=false;$('newDriverForm').setAttribute('aria-busy','false');}}
});
function updateStep(){
  state.stage=Math.max(0,Math.min(3,state.stage));
  for(const stage of document.querySelectorAll('.stage'))stage.hidden=Number(stage.dataset.stage)!==state.stage;
  [...$('steps').children].forEach((el,i)=>{el.dataset.complete=String(i<state.stage);if(i===state.stage)el.setAttribute('aria-current','step');else el.removeAttribute('aria-current');});
  $('backButton').hidden=state.stage===0||state.invoiceSaved;$('nextButton').hidden=state.stage===3;$('createButton').hidden=state.stage!==3||state.invoiceSaved;$('createPrintButton').hidden=state.stage!==3||state.invoiceSaved||!state.business?.canViewPrint;$('createNextButton').hidden=state.stage!==3||state.invoiceSaved;$('openReceiptButton').hidden=!state.invoiceSaved||!state.business?.canViewPrint;
  const labels=['ادامه به خدمات','ادامه به پرداخت','پیش‌نمایش فاکتور',''];$('nextButton').textContent=labels[state.stage]||'ادامه';
}
function validateStage(){
  if(state.stage===0){
    try{const invoiceDate=SodoryarJalali.parse($('invoiceDateText').value);if(invoiceDate>(state.business?.today||SodoryarJalali.todayIso()))throw new Error('تاریخ فاکتور نمی‌تواند در آینده باشد.');setInvoiceDate(invoiceDate);$('invoiceDateText').setCustomValidity('');}catch(error){showStatus(error.message,true);$('invoiceDateText').focus();return false;}
    if(!SodoryarSourceParser.validIranianNationalCode($('nationalCode').value)){showStatus('کد ملی ده‌رقمی معتبر وارد کنید.',true);$('nationalCode').focus();return false;}
    if(!$('driverName').value.trim()){showStatus('نام و نام خانوادگی راننده را وارد کنید.',true);$('driverName').focus();return false;}
    if(state.business.branchRequired&&!$('branch').value){showStatus('شعبهٔ مجاز صدور را انتخاب کنید.',true);$('branch').focus();return false;}
    if(!state.driverFound){showStatus(state.driverType==='freight'?'ابتدا راننده را در فهرست حمل‌ونقل بار ثبت کنید.':'ابتدا راننده را در بانک مرکزی ثبت کنید.',true);return false;}
    return true;
  }
  if(state.stage===1){const data=collectInput();if(!data.serviceIds.length&&!data.extras.length){showStatus('حداقل یک خدمت یا خدمت موردی اضافه کنید.',true);return false;}if(data.extras.length&&(!data.extras[0].title||!data.extras[0].price)){showStatus('عنوان و مبلغ خدمت موردی را کامل کنید.',true);$('extraTitle').focus();return false;}return true;}
  if(state.stage===2){if(!$('noPayment').checked&&!$('paymentAmount').value.trim()){showStatus('مبلغ پرداخت را وارد کنید یا «بدون دریافت فعلی» را انتخاب کنید.',true);$('paymentAmount').focus();return false;}if($('paymentMethod').value==='pos'&&!$('noPayment').checked&&(!$('terminal').value||!$('tracking').value.trim())){showStatus('کارتخوان و شماره پیگیری را تکمیل کنید.',true);$('terminal').focus();return false;}return true;}
  return true;
}
function previewRows(preview){
  const box=$('preview');box.replaceChildren();const rows=[['نوع فاکتور',preview.driverType==='freight'?'حمل‌ونقل بار درون‌شهری':'تاکسیرانی'],['راننده',preview.driverName],['کد ملی',preview.nationalCode],['تاریخ فاکتور',SodoryarJalali.formatIso(preview.date)],['شعبه',preview.branchName],
    ['خدمات',(preview.services||[]).map(x=>`${x.title} · ${numberText(x.price)} تومان`).concat((preview.extras||[]).map(x=>`${x.title} · ${numberText(x.price)} تومان`)).join('، ')],
    ['پرداخت',preview.payments?.length?preview.payments.map(x=>`${x.method==='pos'?'کارتخوان':'نقدی'} · ${numberText(x.amount)} تومان`).join('، '):'بدون دریافت اولیه'],
    ['جمع فاکتور',numberText(preview.total)+' تومان'],['دریافتی',numberText(preview.paid)+' تومان'],['مانده',numberText(preview.remaining)+' تومان']];
  for(const [label,value] of rows){const row=document.createElement('div');row.className='preview-row'+(label==='جمع فاکتور'?' total':'');const a=document.createElement('span');a.textContent=label;const b=document.createElement('strong');b.textContent=value||'—';row.append(a,b);box.append(row);}
}
async function doPreview(){
  const input=collectInput();$('nextButton').disabled=true;form.classList.add('loading');form.setAttribute('aria-busy','true');showStatus('در حال اعتبارسنجی اطلاعات و قیمت روز در صدوریار…');
  try{const result=await request('preview',{method:'POST',body:input});state.preview=result.preview;state.requestKey=crypto.randomUUID().replaceAll('-','');previewRows(state.preview);state.stage=3;updateStep();showStatus('پیش‌نمایش آماده است. همهٔ موارد را بررسی کنید.',false,true);}
  catch(error){showStatus(error.message,true);}finally{$('nextButton').disabled=false;form.classList.remove('loading');form.setAttribute('aria-busy','false');}
}
async function loadInvoiceView(tokenData){
  const review=state.review;resetAccountView();state.review=review;state.token=tokenData.token;
  const generation=authGeneration,token=state.token,key=identityKey(tokenData.user);
  const current=()=>currentRequest(generation,token);
  loginView.hidden=true;invoiceView.hidden=true;setInvoiceDate(SodoryarJalali.todayIso());
  try{
    if(!key)throw new Error('نشست قدیمی است؛ دوباره وارد شوید.');
    const base=await request('bootstrap',{method:'POST'});
    if(!current())return;
    if(identityKey(base.user)!==key)throw new Error('هویت نشست معتبر نیست؛ دوباره وارد شوید.');
    const cached=await chrome.storage.session.get(BUSINESS_CACHE_KEY),entry=cached[BUSINESS_CACHE_KEY];
    if(!current())return;
    state.driverType=state.review?.driverType==='freight'?'freight':'taxi';
    $('driverTypeBadge').textContent=state.driverType==='freight'?'نوع فاکتور: حمل‌ونقل بار درون‌شهری':'نوع فاکتور: تاکسیرانی';$('driverTypeBadge').dataset.type=state.driverType;
    const usable=entry?.identity===key&&entry.data?.driverType===state.driverType&&Array.isArray(entry.data?.services)&&Number.isFinite(entry.savedAt)&&Date.now()-entry.savedAt<BUSINESS_CACHE_TTL_MS;
    state.business={...base,services:usable?entry.data.services:[]};state.catalogReady=!!usable;
    $('accountLabel').textContent=base.user.name?'ورود: '+base.user.name:'حساب صدوریار';
    const fields=state.review?.fields||{};$('nationalCode').value=fields.nationalCode||'';$('driverName').value=fields.driverName||'';resetDriverFlow();
    renderBranches();renderServices();renderTerminals();updateStep();setInvoiceDate(base.today||SodoryarJalali.todayIso());invoiceView.hidden=false;
    showStatus('شعب و کارتخوان‌ها آماده‌اند؛ خدمات هم‌زمان در پس‌زمینه دریافت می‌شوند.',false,true);
    state.catalogPromise=request('catalog',{method:'POST',body:{driverType:state.driverType}}).then(async catalog=>{
      if(!current())return false;
      const selected=[...document.querySelectorAll('input[name="serviceIds"]:checked')].map(x=>x.value);
      state.business.services=Array.isArray(catalog.services)?catalog.services:[];state.catalogReady=true;state.catalogError=null;
      // The service worker checks the currently stored token before accepting a cache write.
      await chrome.runtime.sendMessage({type:'SET_BUSINESS_CACHE',token,identity:key,data:{driverType:state.driverType,services:state.business.services}});
      if(!current())return false;renderServices(selected);return true;
    }).catch(error=>{if(!current())return false;state.catalogError=error.message;renderServices();if(error.permissionRequired)showApiPermissionPrompt(()=>loadInvoiceView(tokenData));throw error;});
    state.catalogPromise.catch(()=>{});
    if(SodoryarSourceParser.validIranianNationalCode(fields.nationalCode||'')&&current())await lookupDriver();
  }catch(error){if(!current())return;if(error.permissionRequired){showApiPermissionPrompt(initialize);return;}await clearToken();showLogin(error.message);}
}
async function initialize(){
  $('extensionVersion').textContent=chrome.runtime.getManifest().version.replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]).replaceAll('.','٫');
  void configureWindowsInstaller();
  setInvoiceDate(SodoryarJalali.todayIso());
  void loadUpdateNotice();
  if(!await chrome.permissions.contains({origins:['https://taxiranico.ir/*']})){showApiPermissionPrompt();return;}
  $('permissionView').hidden=true;
  state.review=await chrome.runtime.sendMessage({type:'GET_DRIVER_REVIEW'});
  let tokenData=await chrome.runtime.sendMessage({type:'GET_EXTENSION_TOKEN'});
  if(!tokenData){
    const session=await chrome.runtime.sendMessage({type:'AUTHENTICATE_FROM_OPEN_WEB_SESSION'});
    if(session?.authenticated)tokenData=await chrome.runtime.sendMessage({type:'GET_EXTENSION_TOKEN'});
  }
  if(tokenData)await loadInvoiceView(tokenData);else showLogin('');
}
async function loadUpdateNotice(){
  try{
    const update=await chrome.runtime.sendMessage({type:'GET_EXTENSION_UPDATE_STATUS'});
    if(!update?.available||!update.latestVersion)return;
    $('updateMessage').textContent=`نسخهٔ ${update.latestVersion} منتشر شده است. برای نصب، دریافت‌کننده را دانلود و اجرا کنید؛ سپس راهنمای نصب را دنبال کنید.`;
    $('updateDownload').href=$('downloadExtension').href||update.downloadUrl||'https://github.com/ali-yousefipour/sodoryar/releases/latest/download/taxiranico-extension-latest-x86.msi';
    $('updateBanner').hidden=false;
  }catch{}
}
$('dismissUpdate').addEventListener('click',()=>{$('updateBanner').hidden=true;});

loginForm.addEventListener('submit',async event=>{
  event.preventDefault();if(!challengeId){showLoginStatus('بررسی امنیتی آماده نیست؛ ابتدا تازه‌سازی کنید.',true);return;}
  $('loginButton').disabled=true;$('refreshChallenge').disabled=true;loginForm.setAttribute('aria-busy','true');showLoginStatus('در حال ورود به صدوریار…');
  try{
    showLoginStatus('در حال انجام بررسی امنیتی…');showChallengeStatus('در حال انجام بررسی امنیتی…');$('challenge').setAttribute('aria-busy','true');const proof=await solveProof(challengeId,challengeDifficulty);
    const data=await request('login',{method:'POST',token:null,body:{username:$('username').value.trim(),password:$('password').value,challenge:challengeId,proof}});
    $('password').value='';const saved=await chrome.runtime.sendMessage({type:'SET_EXTENSION_TOKEN',token:data.token,expiresIn:data.expiresIn,user:data.user});
    if(!saved?.saved)throw new Error('ذخیرهٔ نشست موقت افزونه ناموفق بود.');
    state.review=await chrome.runtime.sendMessage({type:'GET_DRIVER_REVIEW'});await loadInvoiceView({token:data.token,expiresAt:Date.now()+data.expiresIn*1000,user:data.user});
  }catch(error){cancelProof();$('password').value='';showLoginStatus(error.message,true);await loadChallenge();}
  finally{loginForm.setAttribute('aria-busy','false');$('challenge').setAttribute('aria-busy','false');if(!loginView.hidden){$('loginButton').disabled=!challengeId;$('refreshChallenge').disabled=false;}}
});
$('refreshChallenge').addEventListener('click',loadChallenge);
$('connectionTest').addEventListener('click',async()=>{
  const button=$('connectionTest'),result=$('connectionStatus');button.disabled=true;button.setAttribute('aria-busy','true');result.textContent='در حال آزمون ارتباط امن با صدوریار…';result.dataset.error='false';
  try{const challenge=await request('challenge',{token:null});if(!/^[a-f0-9]{64}$/.test(challenge.challenge))throw new Error('پاسخ سرور معتبر نیست.');result.textContent='ارتباط با API صدوریار برقرار است. اگر «بررسی راننده» هنوز خطا می‌دهد، نشست افزونه را خارج و دوباره وارد شوید.';result.dataset.success='true';}
  catch(error){result.textContent=error.message;result.dataset.error='true';if(error.permissionRequired)showApiPermissionPrompt(()=>$('connectionTest').click());}
  finally{button.disabled=false;button.setAttribute('aria-busy','false');}
});
$('grantApiAccess').addEventListener('click',async()=>{
  const button=$('grantApiAccess'),feedback=$('permissionStatus');button.disabled=true;
  try{
    const granted=await chrome.permissions.request({origins:['https://taxiranico.ir/*']});
    if(!granted){feedback.textContent='اجازهٔ اتصال داده نشد. برای ادامه دوباره تلاش کنید.';feedback.dataset.error='true';return;}
    feedback.textContent='';$('permissionView').hidden=true;
    const retry=apiPermissionRetry||initialize;apiPermissionRetry=null;await retry();
  }catch{feedback.textContent='Chrome اجازهٔ اتصال را دریافت نکرد. دوباره تلاش کنید یا دسترسی افزونه را در chrome://extensions بررسی کنید.';feedback.dataset.error='true';$('permissionView').hidden=false;}
  finally{button.disabled=false;}
});
chrome.permissions.onRemoved.addListener(permissions=>{
  if(permissions.origins?.includes('https://taxiranico.ir/*'))showApiPermissionPrompt();
});
$('calendarToggle').addEventListener('click',()=>{const open=$('jalaliCalendar').hidden;if(open){const input=$('invoiceDateText').value;try{const iso=SodoryarJalali.parse(input);setInvoiceDate(iso);}catch{}renderCalendar();$('jalaliCalendar').hidden=false;$('calendarToggle').setAttribute('aria-expanded','true');$('calendarPrev').focus();}else closeCalendar();});
$('calendarPrev').addEventListener('click',()=>moveCalendar(-1));$('calendarNext').addEventListener('click',()=>moveCalendar(1));
$('calendarToday').addEventListener('click',()=>{setInvoiceDate(SodoryarJalali.todayIso());renderCalendar();closeCalendar();$('invoiceDateText').focus();});
$('invoiceDateText').addEventListener('change',()=>{try{setInvoiceDate(SodoryarJalali.parse($('invoiceDateText').value));$('invoiceDateText').setCustomValidity('');}catch(error){$('invoiceDateText').setCustomValidity(error.message);$('invoiceDateText').reportValidity();}});
$('invoiceDateText').addEventListener('blur',()=>{try{setInvoiceDate(SodoryarJalali.parse($('invoiceDateText').value));$('invoiceDateText').setCustomValidity('');}catch{}});
$('jalaliCalendar').addEventListener('keydown',event=>{if(event.key==='Escape'){closeCalendar();$('calendarToggle').focus();}});
$('lookupButton').addEventListener('click',lookupDriver);
$('nationalCode').addEventListener('input',()=>{state.driverFound=false;state.preview=null;state.requestKey='';resetDriverFlow();$('driverName').value='';if(SodoryarSourceParser.validIranianNationalCode(nationalCodeValue()))lookupTimer=setTimeout(lookupDriver,350);$('driverStatus').textContent='';$('driverStatus').dataset.error='false';$('driverStatus').dataset.success='false';showStatus('');});
$('invoiceForm').addEventListener('submit',event=>event.preventDefault());
$('branch').addEventListener('change',()=>{renderTerminals();renderServices();});
$('serviceSearch').addEventListener('input',renderServices);
$('paymentAmount').addEventListener('input',()=>{$('paymentAmount').dataset.edited='1';});
$('paymentMethod').addEventListener('change',()=>{const pos=$('paymentMethod').value==='pos'&&!$('noPayment').checked;$('terminal').hidden=!pos;$('terminalLabel').hidden=!pos;$('tracking').hidden=!pos;$('trackingLabel').hidden=!pos;});
$('noPayment').addEventListener('change',()=>{$('paymentAmount').disabled=$('noPayment').checked;$('paymentMethod').disabled=$('noPayment').checked;const pos=!$('noPayment').checked&&$('paymentMethod').value==='pos';$('terminal').hidden=!pos;$('terminalLabel').hidden=!pos;$('tracking').hidden=!pos;$('trackingLabel').hidden=!pos;});
$('extraTitle').addEventListener('input',updateLocalTotal);$('extraPrice').addEventListener('input',updateLocalTotal);
$('nextButton').addEventListener('click',async()=>{
  if(state.stage===0&&!state.driverFound){if(!await lookupDriver())return;}
  if(!validateStage())return;
  const generation=authGeneration,token=state.token,driverId=driverRequestId;
  if(state.stage===0&&!state.catalogReady&&state.catalogPromise){$('nextButton').disabled=true;showStatus('در حال آماده‌کردن فهرست خدمات…');try{await state.catalogPromise;}catch(error){showStatus(error.message||'خدمات دریافت نشد؛ دوباره تلاش کنید.',true);$('serviceSearch').focus();return;}finally{$('nextButton').disabled=false;}}
  if(!currentRequest(generation,token)||driverId!==driverRequestId)return;
  if(state.stage===2){await doPreview();return;}
  if(state.stage===1){$('paymentAmount').dataset.edited='';updateLocalTotal();}
  state.stage++;updateStep();showStatus('');
});
$('backButton').addEventListener('click',()=>{state.requestKey='';state.preview=null;state.stage=Math.max(0,state.stage-1);updateStep();showStatus('');});
async function openSavedReceipt(){if(!state.createdInvoiceId||!state.business?.canViewPrint)return;await chrome.tabs.create({url:`https://taxiranico.ir/?page=receipt&id=${encodeURIComponent(state.createdInvoiceId)}`});}
async function resetForNextInvoice(){
  await chrome.runtime.sendMessage({type:'CLEAR_DRIVER_REVIEW'});form.reset();state.review=null;state.driverFound=false;state.stage=0;state.preview=null;state.requestKey='';state.invoiceSaved=false;state.createdInvoiceId=null;
  $('paymentAmount').disabled=false;$('paymentMethod').disabled=false;$('paymentAmount').dataset.edited='';$('terminal').hidden=true;$('terminalLabel').hidden=true;$('tracking').hidden=true;$('trackingLabel').hidden=true;
  resetDriverFlow();$('cancelButton').textContent='لغو';setInvoiceDate(state.business?.today||SodoryarJalali.todayIso());renderBranches();renderServices();updateStep();showStatus(state.driverType==='freight'?'برای فاکتور تازه، راننده را از سامانهٔ حمل‌ونقل بار انتقال دهید.':'برای فاکتور تازه، راننده را از تاکسیرانی انتقال دهید.');
}
async function createInvoice(mode='save'){
  if(!state.preview||!state.requestKey||state.invoiceSaved)return;
  for(const id of ['createButton','createPrintButton','createNextButton'])$(id).disabled=true;
  form.classList.add('loading');form.setAttribute('aria-busy','true');showStatus('در حال ثبت فاکتور… لطفاً این پنجره را نبندید.');
  try{
    const result=await request('create',{method:'POST',body:{...collectInput(),requestKey:state.requestKey,quoteDigest:state.preview.quoteDigest}});
    state.invoiceSaved=true;state.createdInvoiceId=Number(result.invoiceId)||null;showStatus(`فاکتور ${result.invoiceNumber||'با موفقیت'} در صدوریار ثبت شد.`,false,true);updateStep();$('cancelButton').textContent='صدور فاکتور بعدی';
    await chrome.runtime.sendMessage({type:'CLEAR_DRIVER_REVIEW'});
    if(mode==='print'&&state.business?.canViewPrint){try{await openSavedReceipt();}catch{showStatus('فاکتور ثبت شد، اما بازکردن صفحهٔ چاپ ممکن نشد. از «مشاهده و چاپ فاکتور» دوباره تلاش کنید.',true);}}
    if(mode==='next')await resetForNextInvoice();
  }catch(error){if(state.invoiceSaved)showStatus('فاکتور ثبت شد؛ برای چاپ از «مشاهده و چاپ فاکتور» استفاده کنید.',true);else showStatus(error.message,true);}finally{for(const id of ['createButton','createPrintButton','createNextButton'])$(id).disabled=false;form.classList.remove('loading');form.setAttribute('aria-busy','false');}
}
$('createButton').addEventListener('click',()=>createInvoice('save'));
$('createPrintButton').addEventListener('click',()=>createInvoice('print'));
$('createNextButton').addEventListener('click',()=>createInvoice('next'));
$('openReceiptButton').addEventListener('click',openSavedReceipt);
$('cancelButton').addEventListener('click',async()=>{
  if(state.invoiceSaved){await resetForNextInvoice();return;}
  await chrome.runtime.sendMessage({type:'CLEAR_DRIVER_REVIEW'});form.reset();state.review=null;state.driverFound=false;state.stage=0;state.preview=null;state.requestKey='';
  $('paymentAmount').disabled=false;$('paymentMethod').disabled=false;$('paymentAmount').dataset.edited='';$('terminal').hidden=true;$('terminalLabel').hidden=true;$('tracking').hidden=true;$('trackingLabel').hidden=true;
  resetDriverFlow();setInvoiceDate(state.business?.today||'');renderBranches();renderServices();updateStep();showStatus('اطلاعات موقت راننده پاک شد.');
});
$('logoutButton').addEventListener('click',async()=>{
  try{await request('logout',{method:'POST'});}catch{}
  await clearToken();$('password').value='';showLogin('از افزونه خارج شدید.');
});
$('openSodoryar').addEventListener('click',()=>chrome.tabs.create({url:'https://taxiranico.ir/'}));
const pinSidePanelButton=$('pinSidePanel');
if(pinSidePanelButton&&chrome.sidePanel?.open){
  pinSidePanelButton.hidden=false;
  pinSidePanelButton.addEventListener('click',()=>{
    chrome.sidePanel.open({windowId:chrome.windows.WINDOW_ID_CURRENT}).catch(()=>{
      showStatus('بازکردن پنل کناری ممکن نشد؛ از آیکون افزونه در نوار ابزار Chrome استفاده کنید.',true);
    });
  });
}
chrome.storage.onChanged.addListener((changes,area)=>{
  if(area==='session'&&changes['extension-access-token']&&state.token&&changes['extension-access-token'].newValue?.token!==state.token){state.token=null;showLogin('حساب کاربری تغییر کرده است؛ دوباره وارد شوید.');return;}
  if(area!=='session'||!changes['pending-driver-review']||!changes['pending-driver-review'].newValue)return;
  const review=changes['pending-driver-review'].newValue;
  if(Date.now()-review.createdAt>30*60*1000)return;
  state.review=review;
  const nextDriverType=review.driverType==='freight'?'freight':'taxi';
  if(invoiceView.hidden)return;
  const hasDraft=!state.invoiceSaved&&(state.stage>0||!!$('driverName').value||!!document.querySelector('input[name="serviceIds"]:checked'));
  if(hasDraft&&!window.confirm('رانندهٔ تازه دریافت شد. اطلاعات فرم فعلی با انتقال تازه جایگزین شود؟')){showStatus('انتقال تازه آماده است؛ برای شروع آن، فرم جاری را لغو کنید.');return;}
  form.reset();state.stage=0;state.driverFound=false;state.preview=null;state.requestKey='';state.invoiceSaved=false;state.createdInvoiceId=null;
  $('paymentAmount').disabled=false;$('paymentMethod').disabled=false;$('paymentAmount').dataset.edited='';$('terminal').hidden=true;$('terminalLabel').hidden=true;$('tracking').hidden=true;$('trackingLabel').hidden=true;
  resetDriverFlow();state.driverType=nextDriverType;$('driverTypeBadge').textContent=state.driverType==='freight'?'نوع فاکتور: حمل‌ونقل بار درون‌شهری':'نوع فاکتور: تاکسیرانی';$('driverTypeBadge').dataset.type=state.driverType;$('cancelButton').textContent='لغو';setInvoiceDate(state.business?.today||'');renderBranches();
  const generation=authGeneration,token=state.token,key=identityKey(state.business?.user);state.business.services=[];state.catalogReady=false;renderServices();
  state.catalogPromise=request('catalog',{method:'POST',body:{driverType:state.driverType}}).then(async catalog=>{if(!currentRequest(generation,token))return;state.business.services=Array.isArray(catalog.services)?catalog.services:[];state.catalogReady=true;await chrome.runtime.sendMessage({type:'SET_BUSINESS_CACHE',token,identity:key,data:{driverType:state.driverType,services:state.business.services}});renderServices();}).catch(error=>{state.catalogError=error.message||'دریافت فهرست خدمات انجام نشد.';renderServices();});
  $('nationalCode').value=review.fields?.nationalCode||'';$('driverName').value=review.fields?.driverName||'';
  updateStep();if(SodoryarSourceParser.validIranianNationalCode(nationalCodeValue()))lookupDriver();else showStatus('اطلاعات را بازبینی یا دستی تکمیل کنید.');
});
initialize().catch(()=>{showApiPermissionPrompt();$('permissionStatus').textContent='راه‌اندازی پنل ناموفق بود؛ دوباره تلاش کنید.';});

