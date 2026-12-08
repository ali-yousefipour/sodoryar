/* Unified invoice revision editor: a continuous form with one documented save.
 * The modal fetches a tenant-authorized snapshot on opening, not one query per row. */
document.addEventListener('DOMContentLoaded',()=>{
  const number=value=>{
    const normalized=String(value??'').trim()
      .replace(/[۰-۹]/g,d=>String(d.charCodeAt(0)-1776))
      .replace(/[٠-٩]/g,d=>String(d.charCodeAt(0)-1632))
      .replace(/[٬،]/g,',');
    return /^(?:\d+|\d{1,3}(?:,\d{3})+)$/.test(normalized)
      ? BigInt(normalized.replace(/,/g,'')):null;
  };
  const formatted=new Intl.NumberFormat('fa-IR');
  const present=value=>formatted.format(value);
  const init=form=>{
    if(form.dataset.revisionInitialized==='1')return;
    form.dataset.revisionInitialized='1';
    const total=form.querySelector('[data-revision-total]');
    const preview=form.querySelector('[data-revision-preview]');
    const override=form.querySelector('input[name="tariff_override"]');
    const balance=form.querySelector('[data-revision-balance]');
    const originalPaid=number(form.dataset.revisionPaid||'0')??0n;
    const paymentItems=form.querySelector('.invoice-edit-payments');
    const receiptSummary=form.querySelector('[data-revision-receipt-summary]');
    const items=form.querySelector('[data-revision-items]');
    const file=form.querySelector('input[name="revision_evidence"]');
    if(!total||!preview||!items)return;
    form.querySelectorAll('input[data-money-input]').forEach(input=>{
      const value=number(input.value);
      if(value!==null)input.value=present(value);
    });
    let totalEdited=false;
    const calculate=(syncTotal=false)=>{
      let sum=0n,last=null,invalid=false,servicePriceChanged=false;
      items.querySelectorAll('[data-revision-row]').forEach(row=>{
        if(row.querySelector('[name$="[remove]"]')?.checked)return;
        const service=row.querySelector('[name$="[service_id]"]')?.value||'';
        const title=row.querySelector('[name$="[title]"]')?.value.trim()||'';
        const priceInput=row.querySelector('[name$="[price]"]');
        if(!priceInput||(!service&&!title&&!priceInput.value.trim()))return;
        const price=number(priceInput.value);
        if(price===null||price<=0n){invalid=true;return;}
        sum+=price;last={price,service};
        if(service && (service!==row.dataset.originalService ||
            price!==(number(row.dataset.originalPrice)||0n)))servicePriceChanged=true;
      });
      if(syncTotal&&!totalEdited&&!invalid)total.value=present(sum);
      const desired=number(total.value);
      if(invalid||desired===null||desired<=0n){
        total.setCustomValidity('مبلغ فاکتور و تمام اقلام باید مثبت و معتبر باشد.');
        preview.textContent='مبلغ معتبر و مثبت برای کل فاکتور و اقلام وارد کنید.';
        return;
      }
      const diff=desired-sum;
      if(diff && (!last||last.price+diff<=0n)){
        total.setCustomValidity('مبلغ کل باید از مجموع سایر اقلام بیشتر باشد.');
        preview.textContent='مبلغ جدید برای اقلام فعلی کافی نیست. قیمت ردیف‌ها را اصلاح کنید.';
        return;
      }
      total.setCustomValidity('');
      if(override){
        override.required=servicePriceChanged||!!(diff&&last?.service);
        override.setAttribute('aria-required',String(override.required));
      }
      preview.textContent='مبلغ کل جدید: '+present(desired)+' تومان. '+(diff
        ? 'اختلاف '+present(diff<0n?-diff:diff)+' تومان، به آخرین قلم '+(diff<0n?'کسر':'افزوده')+' می‌شود.'
        : 'جمع اقلام با مبلغ کل فاکتور برابر است.')
        +(override?.required?' برای تغییر مبلغ یا نوع خدمت، تأیید استثنای تعرفه را انتخاب کنید.':'');
      let correctedPaid=0n,invalidPayment=false,correctedCount=0;
      paymentItems?.querySelectorAll('.invoice-edit-payment').forEach(card=>{
        const input=card.querySelector('input[name$="[amount]"]');
        if(!input)return;
        const amount=number(input.value);
        if(amount===null||amount<=0n){invalidPayment=true;input.setCustomValidity('مبلغ دریافت باید عدد مثبت و معتبر باشد.');return;}
        input.setCustomValidity('');
        correctedPaid+=amount;
        if(amount!==(number(card.dataset.originalAmount)||0n))correctedCount++;
      });
      if(invalidPayment){
        if(balance)balance.textContent='مبلغ همه دریافت‌ها باید معتبر و بیشتر از صفر باشد.';
        return;
      }
      if(receiptSummary)receiptSummary.textContent='جمع دریافت‌ها: '+present(correctedPaid)+
        ' تومان'+(correctedCount?' (تغییر نسبت به ثبت اولیه: '+present(correctedPaid-originalPaid)+' تومان)':'');
      if(balance)balance.textContent=desired>correctedPaid
        ? 'مانده قابل دریافت پس از اصلاح: '+present(desired-correctedPaid)+' تومان'
        : desired<correctedPaid
          ? 'دریافت مازاد '+present(correctedPaid-desired)+' تومان؛ فقط با تأیید شما بستانکاری ثبت می‌شود.'
          : 'فاکتور پس از اصلاح تسویه است.';
    };
    total.addEventListener('input',()=>{
      totalEdited=true;
      total.value=total.value.replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
      calculate();
    });
    const displayMoney=input=>{
      const value=number(input.value);
      if(value!==null)input.value=present(value);
    };
    total.addEventListener('blur',()=>{displayMoney(total);calculate();});
    items.addEventListener('input',event=>{
      if(event.target.matches('[name$="[price]"]'))displayMoney(event.target);
      calculate(true);
    });
    items.addEventListener('change',()=>calculate(true));
    paymentItems?.addEventListener('input',event=>{
      if(event.target.matches('input[name$="[amount]"]')){
        event.target.setCustomValidity('');
        calculate();
      }
    });
    paymentItems?.addEventListener('focusout',event=>{
      if(event.target.matches('input[name$="[amount]"]')){
        displayMoney(event.target);
        calculate();
      }
    });
    form.querySelector('[data-revision-add-item]')?.addEventListener('click',()=>{
      const rows=[...items.querySelectorAll('[data-revision-row]')];
      if(rows.length>=100){preview.textContent='حداکثر ۱۰۰ قلم در یک اصلاحیه قابل ویرایش است.';return;}
      const clone=rows[rows.length-1]?.cloneNode(true);
      if(!clone)return;
      const index=rows.length;
      clone.querySelectorAll('[name]').forEach(field=>{
        field.name=field.name.replace(/items\[\d+\]/,'items['+index+']');
        if(field.type==='checkbox')field.checked=false;
        else if(field.tagName==='SELECT')field.value='';
        else field.value='';
      });
      const caption=clone.querySelector('.invoice-edit-row-number');
      if(caption)caption.textContent=present(index+1);
      clone.dataset.originalService='0';
      clone.dataset.originalPrice='';
      items.append(clone);
      clone.querySelector('input[name$="[title]"]')?.focus();
      calculate(true);
    });
    form.querySelectorAll('[data-revision-method]').forEach(method=>{
      const update=()=>{
        const card=method.closest('.invoice-edit-payment');
        const terminal=card?.querySelector('[data-revision-terminal]');
        const tracking=card?.querySelector('input[name$="[tracking]"]');
        const changedMethod=method.value!==card?.dataset.originalMethod;
        // A legacy POS receipt can lack a terminal/tracking number. Editing
        // unrelated invoice lines must not force a historical receipt rewrite.
        if(terminal)terminal.required=method.value==='pos'&&(changedMethod||card?.dataset.originalTerminal!=='0');
        if(tracking)tracking.required=method.value==='pos'&&(changedMethod||!!card?.dataset.originalTracking);
      };
      method.addEventListener('change',update);
      update();
    });
    file?.addEventListener('change',()=>{
      const chosen=file.files?.[0];
      file.setCustomValidity(chosen&&chosen.size>5*1024*1024?'فایل مستند نباید بزرگ‌تر از ۵ مگابایت باشد.':'');
    });
    form.addEventListener('submit',event=>{
      const picker=form.closest('[data-invoice-editor]')?.querySelector('[data-unified-invoice-date] [data-jalali-iso]')
        ||form.querySelector('.jalali-field [data-jalali-iso]');
      const date=form.querySelector('[data-invoice-date-value]');
      if(date&&picker)date.value=picker.value;
      calculate();
      if(!form.checkValidity()){
        event.preventDefault();
        form.reportValidity();
        return;
      }
      const expected=number(total.value);
      let received=0n;
      form.querySelectorAll('.invoice-edit-payment input[name$="[amount]"]').forEach(input=>{
        received+=number(input.value)??0n;
      });
      const approval=form.querySelector('[data-credit-approval]');
      if(approval)approval.value='0';
      if(expected!==null&&received>expected){
        const excess=received-expected;
        if(!window.confirm('مبلغ دریافتی '+present(excess)+' تومان بیش از مبلغ فاکتور است. آیا می‌خواهید تاکسیران بستانکار شود؟\\nاگر خیر را انتخاب کنید، ثبت اصلاحیه متوقف می‌شود.')){
          event.preventDefault();
          return;
        }
        if(approval)approval.value='1';
      }
    });
    calculate();
  };
  document.querySelectorAll('form[data-invoice-revision-form]').forEach(init);
  document.querySelectorAll('[data-dialog-open]').forEach(trigger=>{
    const dialog=document.getElementById(trigger.dataset.dialogOpen||'');
    if(!dialog?.matches('[data-invoice-editor]'))return;
    const host=dialog.querySelector('[data-invoice-unified-load]');
    if(!host)return;
    trigger.addEventListener('click',()=>{
      if(host.dataset.loaded==='1'||host.dataset.loading==='1')return;
      host.dataset.loading='1';
      host.setAttribute('aria-busy','true');
      host.textContent='در حال بارگذاری تمامی اقلام و دریافت‌های فاکتور…';
      fetch(host.dataset.invoiceAmountUrl,{credentials:'same-origin',headers:{Accept:'text/html'}})
        .then(async response=>{
          if(!response.ok)throw new Error('HTTP '+response.status);
          const markup=await response.text();
          if(!markup.includes('data-invoice-revision-form'))throw new Error('Invalid invoice editor response');
          host.innerHTML=markup;
          host.dataset.loaded='1';
          const form=host.querySelector('form[data-invoice-revision-form]');
          if(form)init(form);
        })
        .catch(()=>{
          host.innerHTML='<p class="alert error" role="alert">بارگذاری اطلاعات فاکتور انجام نشد. پنجره را ببندید و دوباره باز کنید.</p>';
        })
        .finally(()=>{host.dataset.loading='0';host.removeAttribute('aria-busy');});
    });
  });
});
