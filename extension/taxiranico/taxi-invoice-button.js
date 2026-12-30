'use strict';
(() => {
  const MARK='data-sodoryar-invoice-button';
  const textOf=node=>String(node?.innerText||node?.textContent||'').replace(/\s+/g,' ').trim();
  const visible=node=>!!node&&!!(node.offsetWidth||node.offsetHeight||node.getClientRects().length)&&getComputedStyle(node).visibility!=='hidden';
  function requestButton(){
    return [...document.querySelectorAll('button,a,[role="button"]')].find(node=>visible(node)&&/^درخواست\s+جدید$/.test(textOf(node)));
  }
  function fieldValue(words,exclude=[]){
    const fields=[...document.querySelectorAll('input:not([type=hidden]),textarea,select')].filter(visible);
    const matches=fields.map(field=>{
      const labels=[...(field.labels||[])].map(textOf);
      const parent=field.closest('label');if(parent)labels.push(textOf(parent));
      labels.push(field.getAttribute('aria-label')||'',field.getAttribute('placeholder')||'',field.name||'',field.id||'');
      return {field,label:labels.join(' ').toLowerCase()};
    }).filter(row=>words.some(word=>row.label.includes(word))&&!exclude.some(word=>row.label.includes(word)));
    return matches.length===1?String(matches[0].field.value||'').trim():'';
  }
  function sourceFields(){
    const nationalCode=fieldValue(['کد ملی','کدملی','national code','national_code']);
    const firstName=fieldValue(['نام راننده','نام','first_name','firstname'],['خانوادگی','family','last_name','lastname']);
    const lastName=fieldValue(['نام خانوادگی','نام‌خانوادگی','last_name','lastname','family']);
    return {nationalCode,firstName,lastName,driverName:[firstName,lastName].filter(Boolean).join(' ')};
  }
  function addButton(){
    if(document.querySelector(`[${MARK}]`))return;
    const freight=location.origin==='https://ftms.mashhad.ir';
    const original=freight?null:requestButton();if(!freight&&!original)return;
    const button=document.createElement('button');button.type='button';button.className=freight?'sodoryar-ftms-button':(original.className||'');
    if(!freight&&original.getAttribute('style'))button.setAttribute('style',original.getAttribute('style'));
    button.setAttribute(MARK,'');button.setAttribute('aria-label','صدور فاکتور راننده در صدوریار');button.textContent='صدور فاکتور';
    button.addEventListener('click',()=>{
      button.disabled=true;button.setAttribute('aria-busy','true');const fields=sourceFields();
      return Promise.resolve().then(()=>chrome.runtime.sendMessage({type:freight?'START_FREIGHT_INVOICE':'START_INVOICE_FROM_TAXI',fields})).then(result=>{
        if(!result?.ok)throw new Error('open');
        button.title='پنجرهٔ صدور فاکتور باز شد.';button.setAttribute('aria-label','پنجرهٔ مودال‌نمای صدوریار باز شد.');
      }).catch(error=>{
        if(/extension context invalidated/i.test(String(error?.message||error))){
          button.dataset.contextInvalidated='true';button.textContent='صفحه را تازه کنید';button.title='افزونه تازه بارگذاری شده است؛ این صفحه را تازه کنید و دوباره تلاش کنید.';
          button.setAttribute('aria-label','افزونه تازه بارگذاری شده است؛ صفحهٔ تاکسیرانی را تازه کنید و دوباره تلاش کنید.');button.disabled=true;return;
        }
        button.title='پنجره باز نشد؛ آیکن افزونه را از نوار Chrome بزنید.';button.setAttribute('aria-label','پنجرهٔ صدوریار باز نشد؛ آیکن افزونه را از نوار Chrome بزنید.');
      }).finally(()=>{button.setAttribute('aria-busy','false');if(button.dataset.contextInvalidated!=='true')button.disabled=false;});
    });
    if(freight)document.body.append(button);else original.insertAdjacentElement('afterend',button);
  }
  addButton();
  const observer=new MutationObserver(addButton);
  if(document.documentElement)observer.observe(document.documentElement,{childList:true,subtree:true});
})();
