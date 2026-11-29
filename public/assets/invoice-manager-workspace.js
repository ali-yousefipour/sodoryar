/* Accessible, progressive enhancement for manager views. All three reports are server-rendered:
   a direct URL still works without JavaScript and never changes invoice/receipt accounting. */
document.addEventListener('DOMContentLoaded',()=>{
  const root=document.querySelector('[data-manager-workspace]');
  if(!root)return;
  const nav=root.querySelector('[data-manager-tabs]');
  if(!nav)return;
  const links=[...nav.querySelectorAll('[data-manager-tab]')];
  const panels=[...root.querySelectorAll('[data-manager-panel]')];
  const allowed=new Set(['documents','cash','trend']);
  const show=(key,updateUrl=false)=>{
    if(!allowed.has(key))return;
    links.forEach(link=>{
      const active=link.dataset.managerTab===key;
      link.classList.toggle('is-active',active);
      if(active)link.setAttribute('aria-current','page');
      else link.removeAttribute('aria-current');
    });
    panels.forEach(panel=>{panel.hidden=panel.dataset.managerPanel!==key;});
    const form=root.querySelector('.manager-filters [name="view"]');
    if(form)form.value=key;
    if(updateUrl){
      try{
        const url=new URL(window.location.href);
        url.searchParams.set('view',key);
        history.replaceState(history.state,'',url);
      }catch(_){}
    }
  };
  links.forEach((link,index)=>{
    link.addEventListener('click',event=>{
      if(event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
      event.preventDefault();
      show(link.dataset.managerTab,true);
    });
    link.addEventListener('keydown',event=>{
      let next=null;
      if(event.key==='ArrowRight')next=(index+links.length-1)%links.length;
      else if(event.key==='ArrowLeft')next=(index+1)%links.length;
      else if(event.key==='Home')next=0;
      else if(event.key==='End')next=links.length-1;
      if(next===null)return;
      event.preventDefault();links[next].focus();
      show(links[next].dataset.managerTab,true);
    });
  });
  const requested=new URL(window.location.href).searchParams.get('view');
  show(allowed.has(requested)?requested:'documents');
});
