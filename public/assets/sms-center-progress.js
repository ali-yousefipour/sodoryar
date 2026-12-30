(()=>{'use strict';
const dialog=document.querySelector('[data-sms-progress-dialog]');
if(!dialog)return;
const $=(name)=>dialog.querySelector('[data-sms-progress-'+name+']');
const fmt=(n)=>new Intl.NumberFormat('fa-IR').format(Number(n)||0);
let timer=0,activeId=0;
function close(){dialog.close();clearTimeout(timer);timer=0;}
dialog.querySelector('[data-sms-progress-close]')?.addEventListener('click',close);
dialog.addEventListener('click',e=>{if(e.target===dialog)close();});
function render(data,row){
  $('[title]').textContent='عملیات '+fmt(data.id)+' · '+(data.title||'ارسال پیامک');
  $('[percent]').textContent=fmt(data.progress)+'٪';
  $('[sent]').textContent=fmt(data.sent);
  $('[remaining]').textContent=fmt(data.remaining);
  $('[failed]').textContent=fmt(data.failed);
  const meter=$('[meter]'); meter.setAttribute('aria-valuenow',String(data.progress)); $('[bar]').style.width=data.progress+'%';
  const state=$('[state]'),actions=$('[actions]');actions.replaceChildren();
  if(data.worker_state==='disabled')state.textContent='صف متوقف است: پردازشگر ارسال روی هاست غیرفعال است. فعال‌سازی SMS_WORKER_ENABLED و زمان‌بند CLI لازم است.';
  else if(data.worker_state==='stalled')state.textContent='صف بیش از ۵ دقیقه تغییری نداشته؛ زمان‌بند پردازشگر پیامک روی هاست اجرا نمی‌شود یا متوقف شده است.';
  else if(data.remaining)state.textContent='پردازشگر فعال است؛ وضعیت گیرندگان هر چند ثانیه به‌روز می‌شود.';
  else if(data.retryable)state.textContent='پردازش پایان یافته؛ تعدادی پیام با خطای قطعی متوقف شدند و قابل تلاش مجدد هستند.';
  else state.textContent='پردازش این عملیات پایان یافته است.';
  if(data.retryable&&row){
    const original=[...row.querySelectorAll('form')].find(f=>f.querySelector('input[name="action"][value="retry_preflight"]'));
    if(original){
      const button=document.createElement('button');button.type='button';button.className='secondary';button.textContent='تلاش مجدد برای '+fmt(data.retryable)+' پیام ارسال‌نشده';
      button.addEventListener('click',()=>{const check=original.querySelector('input[name="confirm_retry"]');if(check)check.checked=true;original.requestSubmit();});
      actions.append(button);
    }
  }
}
async function poll(row){
  if(!dialog.open)return;
  try{
    const response=await fetch('?page=sms_center&progress='+encodeURIComponent(activeId),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
    if(!response.ok)throw new Error('status');
    const data=await response.json();render(data,row);
    if(data.remaining>0)timer=setTimeout(()=>poll(row),data.worker_state==='active'?2000:15000);
  }catch{ $('[state]').textContent='دریافت وضعیت موقتاً ناموفق بود؛ برای تلاش دوباره پنجره را ببندید و باز کنید.'; }
}
document.querySelectorAll('[data-sms-progress]').forEach(button=>button.addEventListener('click',()=>{
  activeId=Number(button.dataset.smsProgress);const row=button.closest('tr');
  $('[state]').textContent='در حال دریافت وضعیت…';dialog.showModal();poll(row);
}));
})();
