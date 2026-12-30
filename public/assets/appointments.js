(() => {
  'use strict';
  const root = document.querySelector('[data-queue-token]');
  if (!root) return;
  const token = root.dataset.queueToken;
  const mode = root.dataset.queueMode;
  const status = root.querySelector('[data-queue-connection]');
  const audio = root.querySelector('[data-queue-audio]');
  const enable = root.querySelector('[data-queue-enable]');
  const latest = root.querySelector('[data-queue-latest]');
  const key = `sodoryar-queue-call-${token}`;
  let last = Number(localStorage.getItem(key) || 0);
  let soundReady = false;
  let busy = false;
  let leaseActive = mode !== 'pager';
  let device = localStorage.getItem(`sodoryar-pager-device-${token}`);
  if (!device) { device = crypto.randomUUID().replaceAll('-', ''); localStorage.setItem(`sodoryar-pager-device-${token}`, device); }
  const speak = event => {
    latest.textContent = `آخرین فراخوان: ${event.number}، باجه ${event.booth || 'نامشخص'}`;
    if (mode !== 'pager' || event.status !== 'called' || !soundReady || !leaseActive) return;
    if (!('speechSynthesis' in window)) { audio.textContent = 'گفتار فارسی در این مرورگر در دسترس نیست؛ فراخوان روی صفحه می‌ماند.'; return; }
    const utterance = new SpeechSynthesisUtterance(`شماره نوبت ${event.number}، لطفاً به باجه ${event.booth || ''} مراجعه کنید.`);
    utterance.lang = 'fa-IR'; utterance.rate = 0.9;
    utterance.onerror = () => { audio.textContent = 'پخش گفتار ناموفق بود؛ فراخوان روی صفحه باقی است.'; };
    window.speechSynthesis.speak(utterance);
  };
  if (mode !== 'pager') { enable.hidden = true; audio.hidden = true; }
  enable.addEventListener('click', () => {
    if (!('speechSynthesis' in window)) { audio.textContent = 'گفتار در این مرورگر پشتیبانی نمی‌شود؛ فهرست فراخوان‌ها قابل مشاهده است.'; return; }
    const probe = new SpeechSynthesisUtterance('صدای پیجر فعال شد'); probe.lang = 'fa-IR';
    probe.onend = () => { soundReady = true; audio.textContent = 'صدا فعال است.'; enable.hidden = true; };
    probe.onerror = () => { audio.textContent = 'فعال‌سازی صدا ناموفق بود؛ دوباره تلاش کنید.'; };
    window.speechSynthesis.speak(probe);
  });
  const poll = async () => {
    if (busy) return; busy = true;
    try {
      const response = await fetch(`?page=queue_events&token=${encodeURIComponent(token)}`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      if (!response.ok) throw new Error('offline');
      const payload = await response.json(); status.textContent = 'اتصال برقرار است';
      const events = payload.events || [];
      if (!last && events.length) { last = events.at(-1).id; localStorage.setItem(key, String(last)); }
      for (const event of events) if (event.id > last) { last = event.id; localStorage.setItem(key, String(last)); speak(event); }
    } catch { status.textContent = 'ارتباط قطع است؛ تلاش مجدد تا چند ثانیه دیگر'; }
    finally { busy = false; }
  };
  const heartbeat = async () => {
    if (mode !== 'pager') return;
    try {
      const body = new URLSearchParams({ token, device });
      const response = await fetch('?page=queue_heartbeat', { method: 'POST', credentials: 'omit', cache: 'no-store', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
      if (response.status === 409) { leaseActive = false; status.textContent = 'این شعبه پیجر فعال دیگری دارد؛ این دستگاه فراخوان پخش نمی‌کند.'; return; }
      if (!response.ok) throw new Error('offline');
      leaseActive = true;
    } catch { leaseActive = false; status.textContent = 'ثبت وضعیت پیجر ناموفق بود؛ اتصال را بررسی کنید.'; }
  };
  poll(); heartbeat(); window.setInterval(poll, 5000); window.setInterval(heartbeat, 15000);
})();
