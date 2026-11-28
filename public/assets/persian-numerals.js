/* Persian digits in user-facing numbers, without changing machine identifiers,
   numerical HTML input validity, stored values, or network serialization.
   Covers server-rendered and dynamically appended text. */
document.addEventListener('DOMContentLoaded',()=>{
  const fa='۰۱۲۳۴۵۶۷۸۹';
  const digits=value=>String(value).replace(/[0-9]/g,c=>fa[c.charCodeAt(0)-48])
    .replace(/[٠-٩]/g,c=>fa[c.charCodeAt(0)-1632]);
  const ascii=value=>String(value).replace(/[۰-۹]/g,c=>String(c.charCodeAt(0)-1776)).replace(/[٠-٩]/g,c=>String(c.charCodeAt(0)-1632));
  const label=value=>digits(value).replace(/\s*\(شمسی\)/g,'').replace(/\s+شمسی(?=\s|$|[،؛:.)])/g,'').replace(/^شمسی\s+/,'');
  const excluded='script,style,code,pre,[contenteditable],[data-keep-ascii],[data-no-persian-digits]';
  const updateText=node=>{
    if(!node||node.nodeType!==Node.TEXT_NODE || !/[0-9٠-٩]|شمسی/.test(node.nodeValue||''))return;
    if(node.parentElement?.closest(excluded))return;
    const next=label(node.nodeValue);if(next!==node.nodeValue)node.nodeValue=next;
  };
  const scan=node=>{
    if(!node)return;
    if(node.nodeType===Node.TEXT_NODE){updateText(node);return;}
    if(node.nodeType!==Node.ELEMENT_NODE||node.matches(excluded))return;
    const walker=document.createTreeWalker(node,NodeFilter.SHOW_TEXT);
    let text;
    while((text=walker.nextNode()))updateText(text);
    if(node.matches('input[placeholder],textarea[placeholder]') && node.placeholder){
      node.placeholder=label(node.placeholder);
    }
    node.querySelectorAll?.('input[placeholder],textarea[placeholder]').forEach(el=>{
      if(el.placeholder)el.placeholder=label(el.placeholder);
    });
  };
  scan(document.body);
  // Native numeric controls retain ASCII DOM values for min/max/step validation;
  // Persian locale allows browsers that support localized number controls to
  // show national digits without changing the submitted values.
  document.querySelectorAll('input[type="number"]').forEach(input=>input.lang='fa-IR');
  // Added DOM fragments may include financial tables, notifications and modals.
  const observer=new MutationObserver(records=>{
    for(const record of records){
      if(record.type==='characterData')updateText(record.target);
      else record.addedNodes.forEach(node=>{scan(node);if(node.nodeType===Node.ELEMENT_NODE){if(node.matches('input'))localizeInput(node);node.querySelectorAll('input').forEach(localizeInput);}});
    }
  });
  observer.observe(document.body,{subtree:true,childList:true,characterData:true});

  // Only digit-oriented text fields are changed in-place. Native type=number,
  // password, email, slug/username fields and ASCII-validated patterns remain
  // untouched to avoid corrupting application validation and login credentials.
  const isSafeInput=element=>{
    if(!(element instanceof HTMLInputElement))return false;
    if(!['text','tel','search'].includes(element.type))return false;
    if(element.matches('[data-keep-ascii],[data-no-persian-digits],[readonly]'))return false;

    if(element.hasAttribute('pattern') && /[a-zA-Z]/.test(element.pattern.replace(/\\d/g,'')))return false;
    if(element.name && /(?:username|password|slug|csrf|token|nonce|api_key|email|url)/i.test(element.name))return false;
    if(element.dataset.moneyInput!==undefined)return false; // existing money formatter is authoritative
    const mode=element.inputMode;
    const name=element.name||'';
    return /^(numeric|decimal|tel)$/.test(mode)||
      /(?:amount|price|national|mobile|phone|postal|tracking|reference|plate|card_number|terminal_number)/i.test(name);
  };
  const localizeInput=element=>{
    if(!isSafeInput(element)||element.dataset.persianComposing==='1')return;
    if(element.hasAttribute('pattern')&&!element.dataset.persianPattern){
      const original=element.pattern;
      element.dataset.persianPattern=original;
      element.pattern=original.replace(/0-9/g,'0-9۰-۹٠-٩').replace(/\\d/g,'[0-9۰-۹٠-٩]');
    }
    const before=element.value,after=digits(before);
    if(after===before)return;
    const start=element.selectionStart,end=element.selectionEnd;
    element.value=after;
    if(start!==null&&end!==null)element.setSelectionRange(start,end);
  };
  document.querySelectorAll('input').forEach(localizeInput);
  document.addEventListener('compositionstart',event=>{
    if(isSafeInput(event.target))event.target.dataset.persianComposing='1';
  },true);
  document.addEventListener('compositionend',event=>{
    if(isSafeInput(event.target)){delete event.target.dataset.persianComposing;localizeInput(event.target);}
  },true);
  document.addEventListener('input',event=>{const field=event.target;localizeInput(field);queueMicrotask(()=>localizeInput(field));},true);
  document.addEventListener('focusin',event=>localizeInput(event.target));
  document.addEventListener('change',event=>{const field=event.target;queueMicrotask(()=>{localizeInput(field);document.querySelectorAll('input').forEach(localizeInput);});});
  window.addEventListener('pageshow',()=>document.querySelectorAll('input').forEach(localizeInput));
  // Convert Persian keyboard digits back to transport digits only when the form
  // payload is constructed; this does not change what is visible to the user.
  document.addEventListener('formdata',event=>{
    const form=event.target;
    if(!(form instanceof HTMLFormElement))return;
    const data=event.formData;
    const replacements=new Map();
    data.forEach((value,key)=>{
      if(typeof value!=='string'||!/[۰-۹٠-٩]/.test(value))return;
      const associated=[...form.elements].find(field=>field?.name===key);
      if(!associated||!(associated instanceof HTMLInputElement))return;
      const numeric=associated.dataset.moneyInput!==undefined
        ||/^(numeric|decimal|tel)$/.test(associated.inputMode)
        ||/(?:amount|price|national|mobile|phone|postal|tracking|reference|plate|card_number)/i.test(key);
      if(!numeric)return;
      const group=replacements.get(key)||[];
      group.push(value);
      replacements.set(key,group);
    });
    for(const [key] of replacements){
      const originals=data.getAll(key);
      data.delete(key);
      originals.forEach(value=>{
        if(typeof value!=='string'){data.append(key,value);return;}
        data.append(key,value.replace(/[۰-۹]/g,c=>String(c.charCodeAt(0)-1776))
          .replace(/[٠-٩]/g,c=>String(c.charCodeAt(0)-1632)));
      });
    }
  });
});
