'use strict';
document.querySelector('[data-expense-print]')?.addEventListener('click',async()=>{
 const button=document.querySelector('[data-expense-print]');
 if(button.disabled)return;
 button.disabled=true;
 try{
   const pending=[document.fonts?.ready,...Array.from(document.images).map(img=>img.decode?img.decode().catch(()=>{}):Promise.resolve())];
   await Promise.race([Promise.allSettled(pending),new Promise(resolve=>setTimeout(resolve,2500))]);
   window.print();
 }finally{button.disabled=false;}
});
