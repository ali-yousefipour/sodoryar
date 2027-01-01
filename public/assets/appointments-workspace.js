(() => {
  'use strict';
  const form=document.querySelector('[data-appointment-person]');
  if(!form)return;
  const field=name=>form.elements.namedItem(name);
  const mode=form.querySelector('[data-person-mode]'),box=form.querySelector('[data-person-fields]');
  const result=form.querySelector('[data-person-result]'),search=form.querySelector('[data-person-search]');
  const create=form.querySelector('[data-person-new]'),dialog=form.querySelector('[data-person-dialog]');
  let generation=0,identified=false;
  const reset=()=>{generation++;identified=false;create.hidden=true;for(const n of ['first_name','last_name','mobile'])field(n).value='';result.textContent='کد ملی را وارد و جستجو کنید.';};
  mode.addEventListener('change',()=>{box.hidden=mode.value==='anonymous';reset();});
  field('national_code').addEventListener('input',reset);field('driver_type').addEventListener('change',reset);
  search.addEventListener('click',async()=>{
    const current=++generation;search.disabled=true;result.textContent='در حال جستجو…';
    try{
      const body=new URLSearchParams({csrf:field('csrf').value,branch_id:field('branch_id').value,national_code:field('national_code').value,driver_type:field('driver_type').value});
      const response=await fetch('?page=appointment_lookup',{method:'POST',credentials:'same-origin',cache:'no-store',body,headers:{Accept:'application/json'}});
      const data=await response.json();if(current!==generation)return;
      if(!response.ok)throw new Error(data.error||'جستجو انجام نشد؛ دوباره تلاش کنید.');
      if(data.found){identified=true;create.hidden=true;result.textContent=`${data.person.first_name} ${data.person.last_name} · مشخصات از بانک اطلاعات پیدا شد.`;}
      else{identified=false;create.hidden=false;result.textContent='مراجعه‌کننده پیدا نشد؛ مشخصات جدید را ثبت کنید.';}
    }catch(error){if(current===generation)result.textContent=error.message;}
    finally{search.disabled=false;}
  });
  create.addEventListener('click',()=>dialog.showModal());
  form.querySelector('[data-person-cancel]').addEventListener('click',()=>dialog.close());
  form.querySelector('[data-person-confirm]').addEventListener('click',()=>{
    const first=dialog.querySelector('[data-person-first]').value.trim(),last=dialog.querySelector('[data-person-last]').value.trim();
    if(!first){dialog.querySelector('[data-person-first]').focus();return;}
    field('first_name').value=first;field('last_name').value=last;field('mobile').value=dialog.querySelector('[data-person-mobile]').value.trim();
    identified=true;result.textContent=`${first} ${last} · هنگام صدور نوبت ثبت می‌شود.`;dialog.close();
  });
  form.addEventListener('submit',event=>{
    if(mode.value!=='anonymous'&&!identified){event.preventDefault();result.textContent='ابتدا مراجعه‌کننده را جستجو یا مشخصات جدید را تأیید کنید.';search.focus();}
  });
})();
(() => {
  'use strict';
  const displayNumber=value=>{const m=String(value).match(/(?:^|[-_])([0-9]+)$/);return m?Number(m[1]).toLocaleString('fa-IR',{useGrouping:false}):value;};
  const region=document.querySelector('[data-appointment-live]');if(!region)return;
  const status=document.querySelector('[data-appointment-live-status]');let busy=false;
  const element=(tag,text)=>{const node=document.createElement(tag);if(text!==undefined)node.textContent=text;return node;};
  const poll=async()=>{
    if(busy||document.hidden)return;busy=true;
    try{
      const response=await fetch('?page=appointment_queue',{method:'POST',credentials:'same-origin',cache:'no-store',body:new URLSearchParams({csrf:region.dataset.csrf,branch_id:region.dataset.branch}),headers:{Accept:'application/json'}});
      const data=await response.json();if(!response.ok)throw new Error();
      for(const key of ['waiting','called','serving']){const counter=document.querySelector(`[data-queue-stat="${key}"]`);if(counter)counter.textContent=Number(data.counts?.[key]||0).toLocaleString('fa-IR');}
      if(region.contains(document.activeElement)){status.textContent='شمارنده‌ها به‌روز شدند؛ برای حفظ ویرایش شما، ردیف‌ها فعلاً ثابت‌اند.';return;}
      const wrap=element('div');wrap.className='table-wrap';
      const table=element('table'),head=element('thead'),heading=element('tr'),body=element('tbody');
      table.dataset.tableEnhanced='true';
      for(const text of ['نوبت','مراجعه‌کننده','خدمت / روش صدور','وضعیت','اقدام'])heading.append(element('th',text));head.append(heading);table.append(head,body);wrap.append(table);
      for(const row of data.rows||[]){
        const tr=element('tr');
        for(const text of [displayNumber(row.queue_number),row.visitor_name||'مراجعه‌کننده ناشناس',`${row.service_title} · ${row.source==='sms'?'پیامکی':'اپراتور'}`,{waiting:'در انتظار',called:'فراخوان‌شده',serving:'در حال خدمت'}[row.status]])tr.append(element('td',text));
        const cell=element('td'),form=element('form');form.method='post';
        for(const [name,value] of Object.entries({csrf:region.dataset.csrf,branch_id:region.dataset.branch,action:'appointment_action',appointment_id:row.id,request_key:crypto.randomUUID().replaceAll('-','')})){const input=element('input');input.type='hidden';input.name=name;input.value=String(value);form.append(input);}
        const label=element('label','باجه'),booth=element('input');booth.name='booth';booth.value=row.booth||data.booth;booth.required=true;booth.maxLength=40;label.append(booth);form.append(label);
        for(const [op,text] of ({waiting:[['call','فراخوان'],['cancel','لغو']],called:[['start','شروع خدمت'],['recall','فراخوان دوباره'],['noshow','عدم حضور'],['return','بازگشت به صف']],serving:[['complete','اتمام خدمت']]}[row.status]||[])){const button=element('button',text);button.name='operation';button.value=op;form.append(button);}
        if(row.status!=='serving'){const label=element('label','دلیل لغو / عدم حضور'),reason=element('input');reason.name='reason';reason.maxLength=300;label.append(reason);form.append(label);}
        cell.append(form);tr.append(cell);body.append(tr);
      }
      if(!(data.rows||[]).length){const empty=element('p','صف امروز خالی است.');empty.className='appointment-empty';region.replaceChildren(empty);}else region.replaceChildren(wrap);
      status.textContent=`آخرین به‌روزرسانی: ${new Date().toLocaleTimeString('fa-IR')} · نمایش حداکثر ۳۰۰ نوبت فعال`;
    }catch{status.textContent='ارتباط صف قطع است؛ اطلاعات قبلی نمایش داده می‌شود. برای تازه‌سازی دستی «نمایش صف» را بزنید.';}
    finally{busy=false;}
  };
  window.setInterval(poll,10000);
})();
