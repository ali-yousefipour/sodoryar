'use strict';
document.querySelectorAll('[data-correspondence-recipient-list]').forEach(function (select) {
  const fieldset=select.closest('fieldset'), search=fieldset?.querySelector('[data-correspondence-recipient-search]'), status=fieldset?.querySelector('.correspondence-recipient-count');
  const confidentiality=Array.from(select.form?.querySelectorAll('[data-correspondence-confidentiality]')||[]);
  const isConfidential=()=>confidentiality.some(input=>input.checked&&input.value!=='normal');
  if(!search||!status)return;
  const format=function(value){return new Intl.NumberFormat('fa-IR').format(value);};
  const normalize=function(value){return value.toLocaleLowerCase('fa-IR').replace(/[يى]/g,'ی').replace(/ك/g,'ک').trim();};
  function update(){
    const term=normalize(search.value), confidential=isConfidential();
    let visible=0, selected=0, blocked=0;
    Array.from(select.options).forEach(function(option){
      const allowed=!confidential||option.dataset.confidential==='1';
      const matches=!term||normalize(option.textContent||'').includes(term);
      const show=(matches&&allowed)||option.selected;
      option.hidden=!show;
      if(show)visible++;
      if(option.selected){selected++;if(!allowed)blocked++;}
    });
    status.textContent=selected?format(selected)+' گیرنده انتخاب شده · '+format(visible)+' گزینه نمایش داده می‌شود':format(visible)+' گزینه در فهرست';
    if(blocked)status.textContent+=' · برای نامه محرمانه، گیرنده‌های انتخاب‌شده باید مجوز محرمانگی داشته باشند.';
  }
  search.addEventListener('input',update);
  select.addEventListener('change',update);
  confidentiality.forEach(input=>input.addEventListener('change',update));
  update();
});

const allowedTags=new Set(['p','div','br','b','strong','i','em','u','s','sub','sup','ul','ol','li','table','tbody','thead','tr','th','td','h2','h3','blockquote','span','hr','font','a']);
const classPatterns=[/^letter-align-(right|left|center|justify)$/,/^letter-dir-(rtl|ltr)$/,/^letter-size-(10|12|14|16|18|20|24|28|32)$/,/^letter-font-(tahoma|arial|serif)$/,/^letter-color-(black|navy|blue|red|green|gray|purple)$/,/^letter-highlight-(yellow|green|blue)$/,/^letter-line-(compact|normal|relaxed)$/,/^letter-page-break$/,/^letter-divider$/];
function safeLetterMarkup(markup){
  const parsed=new DOMParser().parseFromString('<!doctype html><body>'+markup,'text/html');
  function copy(node){
    if(node.nodeType===Node.TEXT_NODE)return document.createTextNode(node.nodeValue||'');
    if(node.nodeType!==Node.ELEMENT_NODE)return document.createDocumentFragment();
    const source=node,tag=source.tagName.toLowerCase(),children=document.createDocumentFragment();
    Array.from(source.childNodes).forEach(child=>children.append(copy(child)));
    if(['script','style','iframe','object','embed','svg','math','template','form','input','button','textarea','select','noscript','meta','link','base','img','video','audio'].includes(tag))return document.createDocumentFragment();
    if(tag==='a'){
      const href=source.getAttribute('href')||'';
      try{const url=new URL(href,window.location.href);if(url.protocol==='https:'&&!url.username&&!url.password){const link=document.createElement('a');link.href=url.href;link.rel='noopener noreferrer';link.append(children);return link;}}catch(e){}
      return children;
    }
    if(!allowedTags.has(tag))return children;
    if(tag==='br')return document.createElement('br');
    if(tag==='hr'){
      const rule=document.createElement('hr');rule.className=source.classList.contains('letter-page-break')?'letter-page-break':'letter-divider';return rule;
    }
    const element=document.createElement(tag==='font'?'span':tag),classes=[];
    source.classList.forEach(name=>{if(classPatterns.some(pattern=>pattern.test(name)))classes.push(name);});
    const style=source.getAttribute('style')||'';
    const align=style.match(/(?:^|;)\s*text-align\s*:\s*(right|left|center|justify)\s*(?:;|$)/i);
    if(align)classes.push('letter-align-'+align[1].toLowerCase());
    const direction=(source.getAttribute('dir')||'').toLowerCase();if(direction==='rtl'||direction==='ltr')classes.push('letter-dir-'+direction);
    const font=(style.match(/font-family\s*:\s*["']?\s*(tahoma|arial|serif)\b/i)||[])[1];if(font)classes.push('letter-font-'+font.toLowerCase());
    const size=(style.match(/font-size\s*:\s*(10|12|14|16|18|20|24|28|32)(?:px|pt)/i)||[])[1];if(size)classes.push('letter-size-'+size);
    const colors={'#000000':'black','rgb(0, 0, 0)':'black','#1f3a5f':'navy','rgb(31, 58, 95)':'navy','#1565c0':'blue','rgb(21, 101, 192)':'blue','#c62828':'red','rgb(198, 40, 40)':'red','#2e7d32':'green','rgb(46, 125, 50)':'green','#616161':'gray','rgb(97, 97, 97)':'gray','#6a1b9a':'purple','rgb(106, 27, 154)':'purple'};
    const color=(style.match(/(?:^|;)\s*color\s*:\s*([^;]+)\s*(?:;|$)/i)||[])[1];if(color&&colors[color.trim().toLowerCase()])classes.push('letter-color-'+colors[color.trim().toLowerCase()]);
    const highlight=(style.match(/(?:^|;)\s*background-color\s*:\s*(yellow|#fff59d|#c8e6c9|#bbdefb)\s*(?:;|$)/i)||[])[1];if(highlight)classes.push('letter-highlight-'+({yellow:'yellow','#fff59d':'yellow','#c8e6c9':'green','#bbdefb':'blue'}[highlight.toLowerCase()]));
    const line=(style.match(/line-height\s*:\s*(1\.4|1\.8|2)/i)||[])[1];if(line)classes.push('letter-line-'+({'1.4':'compact','1.8':'normal','2':'relaxed'}[line]));
    if(tag==='font'){
      const face=(source.getAttribute('face')||'').toLowerCase();if(['tahoma','arial','serif'].includes(face))classes.push('letter-font-'+face);
      const fontSize=source.getAttribute('size');if(['10','12','14','16','18','20','24','28','32'].includes(fontSize))classes.push('letter-size-'+fontSize);
      const fontColor=(source.getAttribute('color')||'').toLowerCase();if(colors[fontColor])classes.push('letter-color-'+colors[fontColor]);
    }
    if(classes.length)element.className=Array.from(new Set(classes)).join(' ');
    if(['td','th'].includes(tag))['colspan','rowspan'].forEach(key=>{const value=source.getAttribute(key);if(/^[1-9][0-9]?$/.test(value||'')&&Number(value)<=20)element.setAttribute(key,value);});
    const bold=/font-weight\s*:\s*(bold|[6-9]00)/i.test(style),italic=/font-style\s*:\s*italic/i.test(style),decoration=style.match(/text-decoration(?:-line)?\s*:\s*[^;]*(underline|line-through)/i);
    element.append(children);
    if(bold&&!['b','strong'].includes(tag)){const wrapper=document.createElement('strong');wrapper.append(element);return wrapper;}
    if(italic&&!['i','em'].includes(tag)){const wrapper=document.createElement('em');wrapper.append(element);return wrapper;}
    if(decoration&&!['u','s'].includes(tag)){const wrapper=document.createElement(decoration[1].toLowerCase()==='underline'?'u':'s');wrapper.append(element);return wrapper;}
    return element;
  }
  const result=document.createDocumentFragment();Array.from(parsed.body.childNodes).forEach(node=>result.append(copy(node)));return result;
}
function safeLetterHtml(markup){const holder=document.createElement('div');holder.append(safeLetterMarkup(markup));return holder.innerHTML;}

document.querySelectorAll('[data-correspondence-composer]').forEach(function(form){
  const root=form.querySelector('[data-letter-editor]'),edit=root?.querySelector('[data-letter-content]'),plain=root?.querySelector('[data-letter-plain]'),html=root?.querySelector('[data-letter-html]'),status=root?.querySelector('[data-letter-status]');
  if(!root||!edit||!plain||!html)return;
  edit.hidden=false;plain.hidden=true;plain.required=false;
  let range=null,formatPainter=null;
  const setStatus=text=>{if(status)status.textContent=text;};
  function sync(){plain.value=edit.innerText.trim();html.value=safeLetterHtml(edit.innerHTML);}
  function remember(){const selection=window.getSelection();if(selection&&selection.rangeCount&&edit.contains(selection.anchorNode))range=selection.getRangeAt(0).cloneRange();}
  function restore(){edit.focus();if(range){const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);}else remember();}
  function activeBlock(){const selection=window.getSelection();let node=selection?.anchorNode;if(node?.nodeType===Node.TEXT_NODE)node=node.parentElement;const block=node?.closest('p,div,h2,h3,blockquote,li');return block&&edit.contains(block)?block:null;}
  function applyBlockClass(prefix,value){const block=activeBlock();if(!block){setStatus('برای این گزینه، نشانگر را داخل یک بند قرار دهید.');return;}Array.from(block.classList).filter(name=>name.startsWith(prefix)).forEach(name=>block.classList.remove(name));if(value)block.classList.add(prefix+value);sync();}
  function wrapSelection(className){restore();const selection=window.getSelection();if(!selection||!selection.rangeCount||selection.isCollapsed){setStatus('ابتدا بخشی از متن را انتخاب کنید.');return;}const selectedRange=selection.getRangeAt(0);if(!edit.contains(selectedRange.commonAncestorContainer)){setStatus('انتخاب متن در ویرایشگر نامه نیست.');return;}if(!className){let node=selectedRange.commonAncestorContainer;if(node.nodeType===Node.TEXT_NODE)node=node.parentElement;const wrapper=node?.closest('span');if(wrapper&&edit.contains(wrapper))Array.from(wrapper.classList).filter(name=>name.startsWith('letter-highlight-')).forEach(name=>wrapper.classList.remove(name));sync();return;}const wrapper=document.createElement('span');wrapper.className=className;try{selectedRange.surroundContents(wrapper);}catch(e){const fragment=selectedRange.extractContents();wrapper.append(fragment);selectedRange.insertNode(wrapper);}selection.removeAllRanges();const next=document.createRange();next.selectNodeContents(wrapper);selection.addRange(next);range=next.cloneRange();sync();}
  function pasteMarkup(markup){restore();document.execCommand('insertHTML',false,safeLetterHtml(markup));sync();remember();}
  function addText(text){restore();document.execCommand('insertText',false,text);sync();remember();}
  function findLetterText(needle){
    if(!needle)return false;
    const nodes=[],walker=document.createTreeWalker(edit,NodeFilter.SHOW_TEXT);while(walker.nextNode())nodes.push(walker.currentNode);
    if(!nodes.length)return false;
    const selection=window.getSelection();let startNode=selection?.anchorNode,startOffset=selection?.anchorOffset||0;
    if(startNode?.nodeType!==Node.TEXT_NODE||!edit.contains(startNode)){startNode=nodes[0];startOffset=0;}
    let startIndex=nodes.indexOf(startNode);if(startIndex<0){startIndex=0;startOffset=0;}
    for(let pass=0;pass<2;pass++){
      const first=pass===0?startIndex:0,last=pass===0?nodes.length:startIndex+1;
      for(let index=first;index<last;index++){
        const node=nodes[index],content=node.nodeValue||'',from=pass===0&&index===startIndex?startOffset:0,found=content.toLocaleLowerCase('fa-IR').indexOf(needle.toLocaleLowerCase('fa-IR'),from);
        if(found<0)continue;const match=document.createRange();match.setStart(node,found);match.setEnd(node,found+needle.length);selection.removeAllRanges();selection.addRange(match);range=match.cloneRange();remember();edit.focus();return true;
      }
    }
    return false;
  }
  edit.addEventListener('input',function(){sync();remember();});edit.addEventListener('keyup',remember);edit.addEventListener('mouseup',remember);
  edit.addEventListener('paste',function(event){event.preventDefault();const clipboard=event.clipboardData,markup=clipboard?.getData('text/html')||'';if(markup){pasteMarkup(markup);setStatus('متن چسبانده‌شده پاک‌سازی شد و قالب‌های مجاز حفظ شدند.');}else{addText(clipboard?.getData('text/plain')||'');setStatus('متن ساده وارد شد.');}});
  edit.addEventListener('drop',function(event){event.preventDefault();setStatus('برای جلوگیری از ورود محتوای ناامن، فایل را از بخش پیوست‌ها اضافه کنید.');});
  root.querySelectorAll('[data-letter-cmd]').forEach(function(button){
    button.addEventListener('mousedown',function(event){event.preventDefault();});
    button.addEventListener('click',async function(){
      const command=button.dataset.letterCmd;restore();
      if(command==='table')document.execCommand('insertHTML',false,'<table><thead><tr><th>عنوان ۱</th><th>عنوان ۲</th></tr></thead><tbody><tr><td>متن</td><td>متن</td></tr></tbody></table><p><br></p>');
      else if(command==='link'){const value=window.prompt('نشانی HTTPS پیوند را وارد کنید');if(value){try{const url=new URL(value);if(url.protocol==='https:'&&!url.username&&!url.password)document.execCommand('createLink',false,url.href);else setStatus('فقط پیوند امن HTTPS مجاز است.');}catch(e){setStatus('نشانی پیوند معتبر نیست.');}}}
      else if(command==='horizontalRule'||command==='pageBreak')document.execCommand('insertHTML',false,command==='pageBreak'?'<hr class="letter-page-break"><p><br></p>':'<hr class="letter-divider"><p><br></p>');
      else if(command==='direction-rtl')applyBlockClass('letter-dir-','rtl');
      else if(command==='direction-ltr')applyBlockClass('letter-dir-','ltr');
      else if(command==='find'){const value=window.prompt('عبارت مورد جست‌وجو');if(value)setStatus(findLetterText(value)?'عبارت در متن نامه پیدا شد.':'عبارت پیدا نشد.');}
      else if(command==='replace'){const find=window.prompt('عبارت مورد جست‌وجو');if(find){const replacement=window.prompt('جایگزینی با','');if(replacement!==null){const walker=document.createTreeWalker(edit,NodeFilter.SHOW_TEXT),matches=[];while(walker.nextNode()){const node=walker.currentNode,text=node.nodeValue||'';let offset=0,index;while((index=text.toLocaleLowerCase('fa-IR').indexOf(find.toLocaleLowerCase('fa-IR'),offset))!==-1){matches.push({node,start:index,end:index+find.length});offset=index+find.length;}}for(let index=matches.length-1;index>=0;index--){const item=matches[index],selectionRange=document.createRange();selectionRange.setStart(item.node,item.start);selectionRange.setEnd(item.node,item.end);selectionRange.deleteContents();selectionRange.insertNode(document.createTextNode(replacement));}sync();setStatus(matches.length?'جایگزینی در متن نامه انجام شد.':'عبارتی پیدا نشد.');}}}
      else if(command==='copy'||command==='cut'){const selected=window.getSelection()?.toString()||'';if(selected){try{await navigator.clipboard.writeText(selected);if(command==='cut')document.execCommand('delete');setStatus(command==='copy'?'متن انتخاب‌شده کپی شد.':'متن انتخاب‌شده بریده شد.');}catch(e){document.execCommand(command);setStatus('دسترسی به کلیپ‌بورد فراهم نشد؛ از میانبر صفحه‌کلید استفاده کنید.');}}}
      else if(command==='paste'||command==='pasteWord'){try{if(command==='pasteWord'&&navigator.clipboard.read){const items=await navigator.clipboard.read();let markup='';for(const item of items){if(item.types.includes('text/html')){markup=await(await item.getType('text/html')).text();break;}}if(markup)pasteMarkup(markup);else addText(await navigator.clipboard.readText());}else addText(await navigator.clipboard.readText());setStatus(command==='pasteWord'?'محتوای Word پاک‌سازی و وارد شد.':'متن کلیپ‌بورد وارد شد.');}catch(e){setStatus('دسترسی کلیپ‌بورد مجاز نیست؛ با Ctrl+V بچسبانید.');}}
      else if(command==='special'){const symbol=window.prompt('یکی از نشانه‌ها را وارد کنید: — … • § ° « » ؛ ؟','—');if(symbol)addText(symbol.slice(0,12));}
      else if(command==='attachment'){const target=document.getElementById('correspondenceAttachments');if(target)target.scrollIntoView({behavior:'smooth',block:'center'});else setStatus('ابتدا پیش‌نویس را ذخیره کنید تا پیوست‌ها فعال شوند.');}
      else if(command==='maximize'){root.classList.toggle('letter-editor--maximized');document.body.classList.toggle('letter-editor-open',root.classList.contains('letter-editor--maximized'));if(root.classList.contains('letter-editor--maximized'))edit.focus();}
      else if(command==='showBlocks'){root.classList.toggle('letter-editor--show-blocks');button.setAttribute('aria-pressed',String(root.classList.contains('letter-editor--show-blocks')));}
      else if(command==='formatPainter'){const block=activeBlock();if(!formatPainter){if(block){formatPainter=Array.from(block.classList).filter(name=>/^letter-(align|dir|line|size|font|color|highlight)-/.test(name));setStatus('قالب بند انتخاب شد؛ بند مقصد را انتخاب کنید و دوباره «قلم‌مو» را بزنید.');}else setStatus('نشانگر را داخل بند مبدأ قرار دهید.');}else if(block){Array.from(block.classList).filter(name=>/^letter-(align|dir|line|size|font|color|highlight)-/.test(name)).forEach(name=>block.classList.remove(name));formatPainter.forEach(name=>block.classList.add(name));formatPainter=null;sync();setStatus('قالب روی بند مقصد اعمال شد.');}else setStatus('نشانگر را داخل بند مقصد قرار دهید.');}
      else if(command==='newPage')document.execCommand('insertHTML',false,'<p><br></p>');
      else document.execCommand(command,false,null);
      sync();remember();
    });
  });
  root.querySelectorAll('[data-letter-select]').forEach(function(select){select.addEventListener('change',function(){
    restore();const value=select.value,type=select.dataset.letterSelect;
    if(type==='font')wrapSelection('letter-font-'+value);
    else if(type==='size')wrapSelection('letter-size-'+value);
    else if(type==='color')wrapSelection('letter-color-'+value);
    else if(type==='highlight')wrapSelection(value?'letter-highlight-'+value:'');
    else if(type==='line')applyBlockClass('letter-line-',value);
    else if(type==='block')document.execCommand('formatBlock',false,value);
    select.value=type==='font'?'tahoma':(type==='size'?'14':(type==='color'?'black':(type==='highlight'?'':'normal')));sync();remember();
  });});
  document.addEventListener('keydown',function(event){if(event.key==='Escape'&&root.classList.contains('letter-editor--maximized')){root.classList.remove('letter-editor--maximized');document.body.classList.remove('letter-editor-open');}});
  form.addEventListener('submit',function(event){sync();const subject=form.elements.subject;if(!subject?.value.trim()){event.preventDefault();const tab=document.querySelector('[data-correspondence-tab="details"]');tab?.click();subject?.focus();subject?.reportValidity();return;}if(!plain.value.trim()){event.preventDefault();document.querySelector('[data-correspondence-tab="body"]')?.click();edit.focus();setStatus('متن نامه را وارد کنید.');}});
  sync();
});

document.querySelectorAll('[data-correspondence-tab]').forEach(function(tab){
  const tabs=Array.from(document.querySelectorAll('[data-correspondence-tab]'));
  function show(selected){tabs.forEach(item=>{const active=item===selected;item.setAttribute('aria-selected',String(active));item.tabIndex=active?0:-1;const panel=document.getElementById(item.getAttribute('aria-controls'));if(panel)panel.hidden=!active;});const form=document.querySelector('[data-correspondence-composer]'),subject=form?.elements.subject;if(subject)subject.required=selected.dataset.correspondenceTab==='details';}
  function activate(selected){show(selected);selected.focus();}
  show(tabs.find(item=>item.getAttribute('aria-selected')==='true')||tabs[0]);
  tab.addEventListener('click',function(){show(tab);});
  tab.addEventListener('keydown',function(event){if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;event.preventDefault();const index=tabs.indexOf(tab);const next=event.key==='Home'?0:event.key==='End'?tabs.length-1:(index+(event.key==='ArrowRight'?1:-1)+tabs.length)%tabs.length;activate(tabs[next]);});
});

document.querySelectorAll('[data-letter-preview]').forEach(function(button){button.addEventListener('click',function(){
  const dialog=document.getElementById('letterPreviewDialog'),form=document.querySelector('[data-correspondence-composer]'),editor=document.querySelector('[data-letter-content]');if(!dialog||!form||!editor)return;
  dialog.querySelector('[data-preview-subject]').textContent=form.elements.subject?.value.trim()||'بدون موضوع';
  dialog.querySelector('[data-preview-abstract]').textContent=form.elements.abstract?.value.trim()||'';
  const body=dialog.querySelector('[data-preview-body]');body.replaceChildren(safeLetterMarkup(editor.innerHTML));
  const urgency=form.querySelector('[name="priority"]:checked')?.value||'normal',confidentiality=form.querySelector('[name="confidentiality"]:checked')?.value||'normal';
  const labels=[];if(urgency==='urgent')labels.push('فوری');if(urgency==='immediate')labels.push('آنی');if(confidentiality!=='normal')labels.push(confidentiality==='secret'?'سری':'محرمانه');if(form.elements.paper_circulation?.checked)labels.push('گردش کاغذی');
  dialog.querySelector('[data-preview-labels]').textContent=labels.join(' · ');if(typeof dialog.showModal==='function')dialog.showModal();else dialog.setAttribute('open','');
});});
document.querySelectorAll('[data-letter-preview-close]').forEach(button=>button.addEventListener('click',()=>document.getElementById('letterPreviewDialog')?.close()));
document.querySelectorAll('[data-letter-preview-print]').forEach(button=>button.addEventListener('click',function(){document.body.classList.add('letter-print-preview');window.print();window.setTimeout(()=>document.body.classList.remove('letter-print-preview'),1000);}));
