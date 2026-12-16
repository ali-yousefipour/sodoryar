'use strict';
document.querySelectorAll('[data-letter-editor]').forEach(function (root) {
  const edit=root.querySelector('[data-letter-content]'), plain=root.querySelector('[data-letter-plain]'), html=root.querySelector('[data-letter-html]');
  if(!edit||!plain||!html||!root.closest('form'))return;
  edit.hidden=false;plain.hidden=true;plain.required=false;
  let range=null;
  function sync(){plain.value=edit.innerText.trim();html.value=edit.innerHTML;}
  function remember(){const s=window.getSelection();if(s&&s.rangeCount&&edit.contains(s.anchorNode))range=s.getRangeAt(0).cloneRange();}
  function restore(){edit.focus();if(range){const s=window.getSelection();s.removeAllRanges();s.addRange(range);}}
  edit.addEventListener('input',sync);edit.addEventListener('keyup',remember);edit.addEventListener('mouseup',remember);
  // Paste text only to avoid inserting active markup into the live browser DOM.
  edit.addEventListener('paste',function(e){e.preventDefault();document.execCommand('insertText',false,e.clipboardData.getData('text/plain'));sync();});
  edit.addEventListener('drop',function(e){e.preventDefault();});
  root.querySelectorAll('[data-letter-cmd]').forEach(function(btn){
    btn.addEventListener('mousedown',function(e){e.preventDefault();});
    btn.addEventListener('click',function(){
      const cmd=btn.dataset.letterCmd;restore();
      if(cmd==='table')document.execCommand('insertHTML',false,'<table><tbody><tr><td>عنوان</td><td>عنوان</td></tr><tr><td>متن</td><td>متن</td></tr></tbody></table><p><br></p>');
      else if(cmd==='link'){const v=window.prompt('نشانی HTTPS پیوند');if(v){try{const u=new URL(v);if(u.protocol==='https:'&&!u.username&&!u.password)document.execCommand('createLink',false,u.href);}catch(e){}}}
      else document.execCommand(cmd,false,null);
      sync();remember();
    });
  });
  root.closest('form').addEventListener('submit',function(e){sync();if(!plain.value){e.preventDefault();edit.focus();window.alert('متن نامه را وارد کنید.');}});
  sync();
});
