(() => {
  'use strict';
  const integerClips=value=>{
    const number=Number(value);
    if(!Number.isInteger(number)||number<1||number>9999)throw new Error('صوت ضبط‌شده برای شماره‌های ۱ تا ۹۹۹۹ آماده است.');
    const clips=[];let rest=number;
    for(const base of [1000,100]){
      const part=Math.floor(rest/base)*base;rest%=base;
      if(part){
        if(part===7000){clips.push('7','1000');if(rest)clips.push('and');}
        else clips.push(`${part}${rest?'-join':''}`);
      }
    }
    if(rest===55)clips.push('50','and','5');else if(rest)clips.push(String(rest));
    return clips;
  };
  const normalize=value=>String(value).replace(/[۰-۹]/g,c=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[٠-٩]/g,c=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(c)));
  const plan=event=>{
    const match=normalize(event.number).match(/(?:^|-)([0-9]+)$/);
    if(!match)throw new Error('شماره نوبت برای صوت ضبط‌شده معتبر نیست.');
    const booth=normalize(event.booth||'').trim();
    if(!/^[0-9]{1,4}$/.test(booth))throw new Error('برای پخش ضبط‌شده، باجهٔ عددی ۱ تا ۹۹۹۹ تعیین کنید.');
    return ['number',...integerClips(match[1]),'booth',...integerClips(booth),'please'];
  };
  const create=()=>{
    const player=new Audio();player.preload='auto';
    let stopped=false,timer=null;
    const play=clips=>new Promise((resolve,reject)=>{
      stopped=false;let index=0,settled=false;
      const fail=()=>{if(settled)return;settled=true;clearTimeout(timer);player.pause();player.onended=null;player.onerror=null;reject(new Error('پخش فایل صوتی انجام نشد؛ صدا را فعال و اتصال فایل‌های صوت را بررسی کنید.'));};
      const next=()=>{
        clearTimeout(timer);
        if(stopped||settled)return;
        if(index===clips.length){settled=true;player.onended=null;player.onerror=null;resolve();return;}
        player.src=`assets/queue-audio/${clips[index++]}.wav`;player.onended=next;player.onerror=fail;
        timer=setTimeout(fail,15000);
        try{Promise.resolve(player.play()).catch(fail);}catch{fail();}
      };
      next();
    });
    return {test:()=>play(plan({number:'1',booth:'1'})),announce:event=>play(plan(event)),stop:()=>{stopped=true;clearTimeout(timer);player.pause();}};
  };
  const api={integerClips,plan,create};
  if(typeof module!=='undefined'&&module.exports)module.exports=api;
  else window.SodoryarQueueAudio=api;
})();
