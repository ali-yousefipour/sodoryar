/* Unified invoice editor: date, amount and receipts in accessible tabs.
   Changes to tabs never submit a financial movement; amount forms are lazy-loaded. */
document.addEventListener('DOMContentLoaded',()=>{
  // Keep the new total editable while preserving the explicit item ledger.
  // The backend reconciles a total-only change against the last included item.
  const initializeRevisionForms=root=>root.querySelectorAll('form[data-invoice-revision-form]').forEach(form=>{
    if(form.dataset.revisionInitialized==='1')return;
    form.dataset.revisionInitialized='1';
    const total=form.querySelector('[data-revision-total]');
    const preview=form.querySelector('[data-revision-preview]');
    if(!total||!preview)return;
    const number=value=>{
      const ascii=String(value??'').trim().replace(/[۰-۹]/g,d=>String(d.charCodeAt(0)-1776))
        .replace(/[٠-٩]/g,d=>String(d.charCodeAt(0)-1632))
        .replace(/[٬،]/g,',');
      if(!/^(?:\d+|\d{1,3}(?:,\d{3})+)$/.test(ascii))return null;
      return BigInt(ascii.replace(/,/g,''));
    };
    const format=new Intl.NumberFormat('fa-IR');
    // AJAX-inserted monetary fields miss the initial page-load formatter.
    // Normalize their displayed values without changing posted numeric meaning.
    form.querySelectorAll('input[data-money-input]').forEach(field=>{
      const value=number(field.value);
      if(value!==null)field.value=format.format(value);
    });
    const override=form.querySelector('input[name="tariff_override"]');
    let explicitlyEdited=false;
    const refresh=(syncTotal=false)=>{
      let sum=0n,last=null,invalid=false;
      form.querySelectorAll('tbody tr').forEach(row=>{
        if(row.querySelector('[name$="[remove]"]')?.checked)return;
        const service=row.querySelector('[name$="[service_id]"]')?.value||'';
        const title=row.querySelector('[name$="[title]"]')?.value.trim()||'';
        const priceInput=row.querySelector('[name$="[price]"]');
        if(!priceInput||(!service&&!title&&!priceInput.value.trim()))return;
        const price=number(priceInput.value);
        if(price===null){invalid=true;return;}
        sum+=price;last={price,service};
      });
      if(syncTotal&&!explicitlyEdited&&!invalid)total.value=format.format(sum);
      const desired=number(total.value);
      if(invalid||desired===null||desired<=0n){
        preview.textContent='مبلغ معتبر و مثبت وارد کنید؛ مبلغ تمام اقلام نیز باید عددی باشد.';
        total.setCustomValidity('مبلغ فاکتور نامعتبر است.');
        return;
      }
      const difference=desired-sum;
      if(difference!==0n&&(!last||last.price+difference<=0n)){
        preview.textContent='مبلغ جدید از مجموع سایر اقلام کمتر است؛ ابتدا یکی از اقلام را اصلاح کنید.';
        total.setCustomValidity('مبلغ کل با حداقل مبلغ قابل ثبت اقلام سازگار نیست.');
        return;
      }
      total.setCustomValidity('');
      const needsOverride=!!(difference&&last?.service);
      if(override){
        override.required=needsOverride;
        override.setAttribute('aria-required',String(needsOverride));
      }
      if(!difference){
        preview.textContent='جمع اقلام با مبلغ کل برابر است: '+format.format(desired)+' تومان.';
      }else{
        const sign=difference>0n?'افزایش':'کاهش';
        preview.textContent='مبلغ آخرین قلم '+sign+' می‌یابد: '+format.format(last.price)+
          ' ← '+format.format(last.price+difference)+' تومان. '+
          (last.service?'برای تغییر تعرفه خدمت، تأیید استثنا الزامی است.':'')+
          ' دریافت‌های قبلی دست‌نخورده باقی می‌مانند.';
      }
    };
    total.addEventListener('input',()=>{
      explicitlyEdited=true;
      total.value=total.value.replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
      refresh();
    });
    total.addEventListener('blur',()=>{
      const amount=number(total.value);
      if(amount!==null)total.value=format.format(amount);
      refresh();
    });
    form.querySelectorAll('tbody input,tbody select').forEach(field=>
      {field.addEventListener('input',()=>refresh(true));field.addEventListener('change',()=>refresh(true));});
    form.querySelectorAll('tbody input[type="checkbox"]').forEach(field=>
      field.addEventListener('change',()=>refresh(true)));
    refresh();
  });
  initializeRevisionForms(document);
  document.querySelectorAll('[data-invoice-editor]').forEach(dialog=>{
    const tabs=[...dialog.querySelectorAll('[data-invoice-tab]')];
    const panels=[...dialog.querySelectorAll('[data-invoice-panel]')];
    const tablist=dialog.querySelector('.invoice-editor-tabs');
    if(!tabs.length||!panels.length)return;
    tablist?.setAttribute('role','tablist');
    tabs.forEach(tab=>{
      const type=tab.dataset.invoiceTab;
      const panel=panels.find(p=>p.dataset.invoicePanel===type);
      tab.setAttribute('role','tab');
      if(!panel){tab.hidden=true;return;}
      const panelId=dialog.id+'-panel-'+type;
      const tabId=dialog.id+'-tab-'+type;
      tab.id=tabId;panel.id=panelId;
      tab.setAttribute('aria-controls',panelId);
      panel.setAttribute('role','tabpanel');
      panel.setAttribute('aria-labelledby',tabId);
    });
    const visibleTabs=tabs.filter(t=>!t.hidden);
    const activate=(type,focus=false)=>{
      const selected=visibleTabs.find(t=>t.dataset.invoiceTab===type);
      if(!selected)return;
      tabs.forEach(tab=>{
        const active=tab===selected;
        tab.setAttribute('aria-selected',String(active));
        tab.tabIndex=active?0:-1;
      });
      panels.forEach(panel=>{panel.hidden=panel.dataset.invoicePanel!==type;});
      if(type==='amount'){
        const panel=panels.find(p=>p.dataset.invoicePanel==='amount');
        const host=panel?.querySelector('[data-invoice-amount-url]');
        if(host && host.dataset.loaded!=='1' && host.dataset.loading!=='1'){
          host.dataset.loading='1';host.setAttribute('aria-busy','true');
          host.textContent='در حال بارگذاری فرم ویرایش مبلغ…';
          fetch(host.dataset.invoiceAmountUrl,{credentials:'same-origin',headers:{Accept:'text/html'}})
            .then(async response=>{
              if(!response.ok)throw new Error('HTTP '+response.status);
              const markup=await response.text();
              if(!markup.includes('data-invoice-revision-form'))throw new Error('Invalid editor response');
              host.innerHTML=markup;
              host.dataset.loaded='1';
              initializeRevisionForms(host);
            })
            .catch(()=>{
              host.innerHTML='<p class="invoice-payment-error" role="alert">بارگذاری فرم اصلاح مبلغ انجام نشد. دوباره این بخش را انتخاب کنید یا از جزئیات فاکتور استفاده کنید.</p>';
            })
            .finally(()=>{host.dataset.loading='0';host.removeAttribute('aria-busy');});
        }
      }
      if(focus)selected.focus({preventScroll:true});
      dialog.querySelector('.invoice-editor-body')?.scrollTo({top:0,behavior:'instant'});
    };
    visibleTabs.forEach((tab,index)=>{
      tab.addEventListener('click',()=>activate(tab.dataset.invoiceTab));
      tab.addEventListener('keydown',event=>{
        let next;
        if(event.key==='ArrowRight')next=(index+visibleTabs.length-1)%visibleTabs.length;
        else if(event.key==='ArrowLeft')next=(index+1)%visibleTabs.length;
        else if(event.key==='Home')next=0;
        else if(event.key==='End')next=visibleTabs.length-1;
        else return;
        event.preventDefault();
        activate(visibleTabs[next].dataset.invoiceTab,true);
      });
    });
    dialog.addEventListener('close',()=>activate('date'));
    activate('date');
  });
});
