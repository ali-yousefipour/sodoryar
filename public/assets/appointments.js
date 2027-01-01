(() => {
  'use strict';
  const root = document.querySelector('[data-queue-token]');
  if (!root) return;
  const token = root.dataset.queueToken;
  const pager = root.dataset.queueMode === 'pager';
  const recorded = pager && root.dataset.queueAudioMode === 'recorded';
  const recordedPlayer = recorded && window.SodoryarQueueAudio ? window.SodoryarQueueAudio.create() : null;
  const status = root.querySelector('[data-queue-connection]');
  const audio = root.querySelector('[data-queue-audio]');
  const enable = root.querySelector('[data-queue-enable]');
  const latest = root.querySelector('[data-queue-latest]');
  const voiceSelect = root.querySelector('[data-queue-voice]');
  const pendingLabel = root.querySelector('[data-queue-pending]');
  const retry = root.querySelector('[data-queue-retry]');
  const storageKey = `sodoryar-${pager ? 'pager' : 'display'}-state-${token}`;
  const read = key => { try { return localStorage.getItem(key); } catch { return null; } };
  const write = (key, value) => { try { localStorage.setItem(key, value); } catch { audio.textContent = 'ذخیره وضعیت در این مرورگر ممکن نیست؛ صفحه را هنگام کار نبندید.'; } };
  let saved;
  try { saved = JSON.parse(read(storageKey) || 'null'); } catch { saved = null; }
  let last = Number(saved?.last ?? read(`sodoryar-queue-call-${token}`) ?? root.dataset.queueCursor ?? 0);
  let pending = Array.isArray(saved?.pending) ? saved.pending.filter(e => Number.isSafeInteger(e.id) && typeof e.number === 'string').slice(0, 100) : [];
  let soundReady = false, speaking = false, busy = false, leaseActive = !pager, tabOwnsPager = !pager;
  let voices = [], activeUtterance = null, watchdog = null;
  let device = read(`sodoryar-pager-device-${token}`);
  if (!device) { device = crypto.randomUUID().replaceAll('-', ''); write(`sodoryar-pager-device-${token}`, device); }
  const save = () => {
    write(storageKey, JSON.stringify({ last, pending }));
    pendingLabel.textContent = `${pending.length.toLocaleString('fa-IR')} فراخوان در انتظار پخش`;
    retry.hidden = !pager || pending.length === 0;
  };
  const loadVoices = () => {
    if (recorded) {
      voiceSelect.replaceChildren();const option=document.createElement('option');option.value='recorded';option.textContent='بستهٔ صوت فارسی شعبه (بدون نیاز به گفتار مرورگر)';voiceSelect.append(option);voiceSelect.disabled=true;return;
    }
    if (!pager || !('speechSynthesis' in window)) return;
    const selected = voiceSelect.value;
    voices = window.speechSynthesis.getVoices().filter(v => /^fa(?:-|_|$)/i.test(v.lang));
    voiceSelect.replaceChildren();
    const fallback = document.createElement('option'); fallback.value = ''; fallback.textContent = voices.length ? 'انتخاب صدای فارسی' : 'صدای فارسی نصب نیست'; voiceSelect.append(fallback);
    voices.forEach((v, i) => { const option = document.createElement('option'); option.value = String(i); option.textContent = v.name; voiceSelect.append(option); });
    voiceSelect.value = selected && voices[Number(selected)] ? selected : (voices.length ? '0' : '');
    if (!voices.length) { soundReady = false; audio.textContent = 'صدای فارسی در این مرورگر پیدا نشد. صدای فارسی سیستم را نصب کنید یا پیجر را روی دستگاه دارای گفتار فارسی باز کنید. فراخوان‌ها در صف باقی می‌مانند.'; }
  };
  const digits = value => String(value).replace(/[۰-۹]/g, c => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[٠-٩]/g, c => String('٠١٢٣٤٥٦٧٨٩'.indexOf(c)));
  const numberLabel = value => { const found = digits(value).match(/(?:^|[-_])([0-9]+)$/); return found ? String(Number(found[1])).replace(/[0-9]/g,c=>'۰۱۲۳۴۵۶۷۸۹'[c]) : String(value); };
  const announcement = event => `شماره نوبت ${digits(numberLabel(event.number))}، لطفاً به باجه ${digits(event.booth || '')} مراجعه کنید.`;
  const playRecording = (event, done) => {
    if(!recordedPlayer){soundReady=false;enable.disabled=false;audio.textContent='بستهٔ صوت بارگیری نشد؛ صفحه را تازه‌سازی و اتصال فایل‌های صوت را بررسی کنید.';return;}
    speaking=true;
    const failed=error=>{speaking=false;soundReady=false;enable.disabled=false;audio.textContent=`${error.message || 'پخش صدا انجام نشد.'} فراخوان حذف نشده است.`;};
    try{(event?recordedPlayer.announce(event):recordedPlayer.test()).then(()=>{speaking=false;done();}).catch(failed);}catch(error){failed(error);}
  };
  const speak = (text, done) => {
    const voice = voices[Number(voiceSelect.value)];
    if (!voice || voiceSelect.value === '') { soundReady = false; audio.textContent = 'ابتدا یک صدای فارسی انتخاب و آزمون صدا را اجرا کنید.'; return; }
    speaking = true;
    activeUtterance = new SpeechSynthesisUtterance(text); activeUtterance.voice = voice; activeUtterance.lang = voice.lang; activeUtterance.rate = 0.9;
    let finished = false;
    const finish = success => {
      if (finished) return; finished = true; clearTimeout(watchdog); speaking = false; activeUtterance = null;
      if (!success) { soundReady = false; audio.textContent = 'پخش صدا کامل نشد؛ فراخوان حذف نشده است. بلندگو و صدای سیستم را بررسی و آزمون صدا را تکرار کنید.'; enable.disabled = false; return; }
      done();
    };
    activeUtterance.onend = () => finish(true);
    activeUtterance.onerror = () => finish(false);
    watchdog = window.setTimeout(() => { finish(false); window.speechSynthesis.cancel(); }, 30000);
    try { window.speechSynthesis.resume(); window.speechSynthesis.speak(activeUtterance); } catch { finish(false); }
  };
  const drain = () => {
    if (!pager || !tabOwnsPager || !soundReady || !leaseActive || speaking || !pending.length) return;
    const event = pending[0];
    latest.textContent = `در حال فراخوان: ${numberLabel(event.number)}، باجه ${event.booth || 'نامشخص'}`;
    const completed = () => {
      pending = pending.filter(item => item.id !== event.id); save(); audio.textContent = 'صدا فعال است؛ فراخوان با موفقیت پخش شد.'; drain();
    };
    if(recorded)playRecording(event,completed);else speak(announcement(event),completed);
  };
  if (!pager) { root.querySelector('[data-queue-sound-controls]').hidden = true; }
  enable.addEventListener('click', () => {
    if (speaking) return;
    if (!tabOwnsPager) { audio.textContent = 'پیجر در تب دیگری فعال است یا قفل مرورگر در دسترس نیست؛ فقط یک تب پیجر باز نگه دارید.'; return; }
    if(recorded){
      enable.disabled=true;playRecording(null,()=>{soundReady=true;enable.disabled=false;enable.textContent='آزمون دوباره صدا';audio.textContent='صوت ضبط‌شده فعال است؛ این صفحه را روی دستگاه پیجر باز نگه دارید.';drain();});return;
    }
    if (!('speechSynthesis' in window)) { audio.textContent = 'این مرورگر گفتار را پشتیبانی نمی‌کند؛ از مرورگر دارای گفتار فارسی استفاده کنید.'; return; }
    loadVoices();
    if (!voices.length) return;
    enable.disabled = true;
    speak('آزمون صدای پیجر. شماره نوبت یک، لطفاً به باجه یک مراجعه کنید.', () => {
      soundReady = true; enable.disabled = false; enable.textContent = 'آزمون دوباره صدا'; audio.textContent = 'صدا فعال است. این صفحه را روی دستگاه پیجر باز نگه دارید.'; drain();
    });
  });
  retry.addEventListener('click', () => { if (!soundReady) enable.click(); else drain(); });
  voiceSelect.addEventListener('change', () => { soundReady = false; audio.textContent = 'صدا تغییر کرد؛ آزمون صدا را اجرا کنید.'; });
  const renderCurrent = rows => {
    const board = root.querySelector('.queue-current'); board.replaceChildren();
    if (!rows.length) { const empty = document.createElement('p'); empty.textContent = 'در انتظار فراخوان نوبت بعدی'; board.append(empty); }
    rows.forEach(row => {
      const card = document.createElement('article'); card.className='queue-ticket';
      const add=(tag,value,className)=>{const el=document.createElement(tag);el.textContent=value;el.className=className;card.append(el);};
      add('span','شماره نوبت','queue-ticket-label');add('strong',numberLabel(row.number),'queue-ticket-number');
      if(root.dataset.showService==='1')add('span',row.service,'queue-service');
      if(row.person)add('span',row.person,'queue-person');
      if(root.dataset.showBooth==='1')add('span',`باجه ${row.booth || '—'}${row.operator ? ` (${row.operator})` : ''}`,'queue-booth');
      add('span',row.status==='serving'?'در حال خدمت':'لطفاً مراجعه کنید','queue-ticket-status');
      board.append(card);
    });
  };
  const poll = async () => {
    if (pager && !tabOwnsPager) return;
    if (busy) return; busy = true;
    try {
      const response = await fetch(`?page=queue_events&token=${encodeURIComponent(token)}&after=${last}`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      if (!response.ok) throw new Error('offline');
      const payload = await response.json();
      status.textContent = pager && !leaseActive ? 'پیجر این دستگاه هنوز فعال نیست؛ وضعیت اتصال دستگاه را بررسی کنید.' : 'اتصال برقرار است';
      for (const event of payload.events || []) {
        if (event.id <= last) continue;
        if (pager && pending.length >= 100) { audio.textContent = 'صف صوت پر است؛ فراخوان‌های معوق را بررسی کنید.'; break; }
        if (pager) pending.push(event);
        last = event.id; save(); latest.textContent = `آخرین فراخوان: ${numberLabel(event.number)}، باجه ${event.booth || 'نامشخص'}`;
      }
      if (Array.isArray(payload.current)) renderCurrent(payload.current);
      drain();
    } catch { status.textContent = 'ارتباط قطع است؛ فراخوان‌های پخش‌نشده محفوظ‌اند و اتصال دوباره بررسی می‌شود.'; }
    finally { busy = false; }
  };
  const heartbeat = async () => {
    if (!pager || !tabOwnsPager) return;
    try {
      const response = await fetch('?page=queue_heartbeat', { method: 'POST', credentials: 'omit', cache: 'no-store', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ token, device }) });
      if (response.status === 409) { leaseActive = false; status.textContent = 'پیجر دیگری برای شعبه فعال است؛ این دستگاه صدا پخش نمی‌کند.'; return; }
      if (!response.ok) throw new Error('offline');
      leaseActive = true; drain();
    } catch { leaseActive = false; status.textContent = 'ارتباط پیجر با شعبه قطع است؛ فراخوان‌های معوق حفظ شده‌اند.'; }
  };
  if (!pager) save();
  loadVoices();
  if ('speechSynthesis' in window) window.speechSynthesis.addEventListener('voiceschanged', loadVoices);
  if (pager && navigator.locks) {
    navigator.locks.request(`sodoryar-pager-${token}`, { ifAvailable: true }, lock => {
      if (!lock) { status.textContent = 'این پیجر در تب دیگری باز است؛ فقط یک تب صدا پخش می‌کند.'; return; }
      tabOwnsPager = true; save(); heartbeat().then(poll); return new Promise(() => {});
    }).catch(() => { audio.textContent = 'قفل پیجر در این مرورگر در دسترس نیست؛ مرورگر را به‌روزرسانی کنید.'; });
  } else if (pager) { audio.textContent = 'برای جلوگیری از پخش تکراری، پیجر به مرورگر دارای Web Locks مانند Chrome به‌روز نیاز دارد.'; }
  heartbeat().then(poll); window.setInterval(poll, 5000); window.setInterval(heartbeat, 15000);
})();
