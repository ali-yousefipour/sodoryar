(() => {
  'use strict';
  const root = document.querySelector('[data-queue-token]');
  if (!root) return;
  const token = root.dataset.queueToken;
  const pager = root.dataset.queueMode === 'pager';
  const status = root.querySelector('[data-queue-connection]');
  const audio = root.querySelector('[data-queue-audio]');
  const enable = root.querySelector('[data-queue-enable]');
  const latest = root.querySelector('[data-queue-latest]');
  const voiceSelect = root.querySelector('[data-queue-voice]');
  const chime = root.querySelector('[data-queue-chime]');
  const rateControl = root.querySelector('[data-queue-rate]');
  const chimeEnabled = root.querySelector('[data-queue-chime-enabled]');
  const volumeControl = root.querySelector('[data-queue-volume]');
  const pendingLabel = root.querySelector('[data-queue-pending]');
  const retry = root.querySelector('[data-queue-retry]');
  const storageKey = `sodoryar-${pager ? 'pager' : 'display'}-state-${token}`;
  const audioSettingsKey = `sodoryar-pager-audio-settings-${token}`;
  const read = key => { try { return localStorage.getItem(key); } catch { return null; } };
  const write = (key, value) => { try { localStorage.setItem(key, value); } catch { audio.textContent = 'ذخیره وضعیت در این مرورگر ممکن نیست؛ صفحه را هنگام کار نبندید.'; } };
  let audioSettings = {};
  try { audioSettings = JSON.parse(read(audioSettingsKey) || '{}') || {}; } catch { audioSettings = {}; }
  if (rateControl) rateControl.value = String([0.75, 0.9, 1.05, 1.2].includes(Number(audioSettings.rate)) ? audioSettings.rate : 0.9);
  if (chimeEnabled) chimeEnabled.checked = audioSettings.chime !== false;
  if (volumeControl) volumeControl.value = String(Math.max(0, Math.min(100, Number.isFinite(Number(audioSettings.volume)) ? Number(audioSettings.volume) : 80)));
  const saveAudioSettings = () => {
    audioSettings = { rate: Number(rateControl?.value || 0.9), chime: chimeEnabled?.checked !== false, volume: Number(volumeControl?.value || 80), voiceName: voices[Number(voiceSelect?.value)]?.name || audioSettings.voiceName || '', voiceLang: voices[Number(voiceSelect?.value)]?.lang || audioSettings.voiceLang || '' };
    write(audioSettingsKey, JSON.stringify(audioSettings));
  };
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
    if (!pager || !('speechSynthesis' in window)) return;
    const selected = voiceSelect.value;
    voices = window.speechSynthesis.getVoices().filter(v => /^fa(?:-|_|$)/i.test(v.lang));
    voiceSelect.replaceChildren();
    const fallback = document.createElement('option'); fallback.value = ''; fallback.textContent = voices.length ? 'انتخاب صدای فارسی' : 'صدای فارسی نصب نیست'; voiceSelect.append(fallback);
    voices.forEach((v, i) => { const option = document.createElement('option'); option.value = String(i); option.textContent = v.name; voiceSelect.append(option); });
    const preferred = voices.findIndex(v => v.name === audioSettings.voiceName && v.lang === audioSettings.voiceLang);
    voiceSelect.value = selected && voices[Number(selected)] ? selected : (preferred >= 0 ? String(preferred) : (voices.length ? '0' : ''));
    if (!voices.length) { soundReady = false; audio.textContent = 'صدای فارسی در این مرورگر پیدا نشد. صدای فارسی سیستم را نصب کنید یا پیجر را روی دستگاه دارای گفتار فارسی باز کنید. فراخوان‌ها در صف باقی می‌مانند.'; }
    else saveAudioSettings();
  };
  const digits = value => String(value).replace(/[۰-۹]/g, c => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[٠-٩]/g, c => String('٠١٢٣٤٥٦٧٨٩'.indexOf(c)));
  const announcement = event => `شماره نوبت ${digits(event.number).replace(/[-_]/g, ' ')}، لطفاً به باجه ${digits(event.booth || '')} مراجعه کنید.`;
  const speak = (text, done) => {
    const voice = voices[Number(voiceSelect.value)];
    if (!voice || voiceSelect.value === '') { soundReady = false; audio.textContent = 'ابتدا یک صدای فارسی انتخاب و آزمون صدا را اجرا کنید.'; return; }
    speaking = true;
    let finished = false;
    const finish = success => {
      if (finished) return; finished = true; clearTimeout(watchdog); speaking = false; activeUtterance = null;
      if (!success) { soundReady = false; audio.textContent = 'پخش صدا کامل نشد؛ فراخوان حذف نشده است. بلندگو و صدای سیستم را بررسی و آزمون صدا را تکرار کنید.'; enable.disabled = false; return; }
      done();
    };
    const announce = () => {
      if (finished) return;
      activeUtterance = new SpeechSynthesisUtterance(text); activeUtterance.voice = voice; activeUtterance.lang = voice.lang; activeUtterance.rate = Math.max(0.6, Math.min(1.4, Number(rateControl?.value || 0.9))); activeUtterance.volume = Math.max(0, Math.min(1, Number(volumeControl?.value ?? 80) / 100));
      activeUtterance.onend = () => finish(true);
      activeUtterance.onerror = () => finish(false);
      watchdog = window.setTimeout(() => { finish(false); window.speechSynthesis.cancel(); }, 30000);
      try { window.speechSynthesis.resume(); window.speechSynthesis.speak(activeUtterance); } catch { finish(false); }
    };
    if (chime && chimeEnabled?.checked !== false) {
      try { chime.pause(); chime.currentTime = 0; chime.volume = Math.max(0, Math.min(1, Number(volumeControl?.value ?? 80) / 100)); const play = chime.play(); if (play && typeof play.catch === 'function') play.catch(() => {}); }
      catch { /* Speech synthesis remains the fallback. */ }
      announce();
    } else announce();
  };
  const drain = () => {
    if (!pager || !tabOwnsPager || !soundReady || !leaseActive || speaking || !pending.length) return;
    const event = pending[0];
    latest.textContent = `در حال فراخوان: ${event.number}، باجه ${event.booth || 'نامشخص'}`;
    speak(announcement(event), () => {
      pending = pending.filter(item => item.id !== event.id); save(); audio.textContent = 'صدا فعال است؛ فراخوان با موفقیت پخش شد.'; drain();
    });
  };
  if (!pager) { root.querySelector('[data-queue-sound-controls]').hidden = true; }
  enable.addEventListener('click', () => {
    if (speaking) return;
    if (!tabOwnsPager) { audio.textContent = 'پیجر در تب دیگری فعال است یا قفل مرورگر در دسترس نیست؛ فقط یک تب پیجر باز نگه دارید.'; return; }
    if (!('speechSynthesis' in window)) { audio.textContent = 'این مرورگر گفتار را پشتیبانی نمی‌کند؛ از مرورگر دارای گفتار فارسی استفاده کنید.'; return; }
    loadVoices();
    if (!voices.length) return;
    enable.disabled = true;
    speak('آزمون صدای پیجر. شماره نوبت یک، لطفاً به باجه یک مراجعه کنید.', () => {
      soundReady = true; enable.disabled = false; enable.textContent = 'آزمون دوباره صدا'; audio.textContent = 'صدا فعال است. این صفحه را روی دستگاه پیجر باز نگه دارید.'; drain();
    });
  });
  retry.addEventListener('click', () => { if (!soundReady) enable.click(); else drain(); });
  voiceSelect.addEventListener('change', () => { soundReady = false; saveAudioSettings(); audio.textContent = 'صدا تغییر کرد؛ آزمون صدا را اجرا کنید.'; });
  rateControl?.addEventListener('change', () => { soundReady = false; saveAudioSettings(); audio.textContent = 'سرعت گفتار تغییر کرد؛ آزمون صدا را اجرا کنید.'; });
  chimeEnabled?.addEventListener('change', () => { saveAudioSettings(); audio.textContent = chimeEnabled.checked ? 'صدای هشدار فعال شد.' : 'صدای هشدار غیرفعال شد؛ اعلام گفتاری برقرار می‌ماند.'; });
  volumeControl?.addEventListener('input', saveAudioSettings);
  const renderCurrent = rows => {
    const board = root.querySelector('.queue-current'); board.replaceChildren();
    if (!rows.length) { const empty = document.createElement('p'); empty.textContent = 'در انتظار فراخوان نوبت بعدی'; board.append(empty); }
    rows.forEach(row => {
      const card = document.createElement('article');
      [row.number, ...(root.dataset.showService === '1' ? [row.service] : []), ...(root.dataset.showBooth === '1' ? [`باجه ${row.booth || '—'}`] : []), row.status === 'serving' ? 'در حال خدمت' : 'لطفاً مراجعه کنید'].forEach((value, i) => { const el = document.createElement(i === 0 ? 'strong' : 'span'); el.textContent = value; card.append(el); });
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
        last = event.id; save(); latest.textContent = `آخرین فراخوان: ${event.number}، باجه ${event.booth || 'نامشخص'}`;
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
