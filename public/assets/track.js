'use strict';
(() => {
  const root = document.querySelector('[data-track]');
  const status = document.getElementById('status');
  const note = document.getElementById('push-note');
  const btn = document.getElementById('push-btn');
  const csrf = document.querySelector('meta[name=csrf-token]').content;
  let calls = Number(root.dataset.calls);
  let timer = null;
  let leaving = null;
  let finished = false;

  // بعد «تم التسليم» وحده: شكر ثم عودة للصفحة الرئيسية. المس في التقييم يوقف العدّ.
  function finish() {
    if (finished) return;
    finished = true;
    clearInterval(timer);
    document.getElementById('done').classList.remove('hidden');
    btn?.classList.add('hidden');
    note.classList.add('hidden');
    document.getElementById('install')?.remove();
    const rate = document.getElementById('rate');
    rate?.classList.remove('hidden');
    let left = 3;
    leaving = setInterval(() => {
      if (document.hidden) return;
      document.getElementById('count').textContent = String(--left);
      if (left <= 0) { clearInterval(leaving); location.replace(root.dataset.home); }
    }, 1000);
    // يبقى مكان السطر محجوزًا: إخفاؤه يحرّك النجوم من تحت الإصبع فتضيع الضغطة.
    const stay = () => { clearInterval(leaving); document.getElementById('countdown').classList.add('invisible'); };
    if (rate?.querySelector('form')) ['pointerdown', 'focusin'].forEach((type) => rate.addEventListener(type, stay, { once: true }));
  }

  async function poll() {
    if (finished) return;
    try {
      const r = await fetch(root.dataset.track, { cache: 'no-store' });
      if (r.status === 410) return location.replace(root.dataset.home);
      if (!r.ok) return;
      const d = await r.json();
      status.textContent = d.label;
      status.className = `status ${d.status}`;
      if (d.calls > calls) { navigator.vibrate?.([300, 150, 300, 150, 500]); }
      calls = d.calls;
      document.getElementById('rate')?.classList.toggle('hidden', !['ready', 'called', 'delivered'].includes(d.status));
      delete note.dataset.offline;
      document.getElementById('home').classList.toggle('hidden', d.status !== 'cancelled');
      if (d.status === 'delivered') finish();
    } catch { note.textContent = 'انقطع الاتصال، سنعيد المحاولة…'; }
  }
  if (root.dataset.status === 'delivered') finish();
  else {
    timer = setInterval(() => { if (!document.hidden) poll(); }, 4000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
  }

  // ===== إشعارات الجوال =====
  if (!btn || finished) return;
  const ua = navigator.userAgent;
  const ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  const installed = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  const explain = (text) => { btn.classList.add('hidden'); note.textContent = text; };

  if (ios && !installed) return explain('على iPhone تعمل التنبيهات من التطبيق المثبّت: أضف حاضر نداء إلى الشاشة الرئيسية ثم افتحه من أيقونته وفعّلها. أو أبقِ هذه الصفحة مفتوحة.');
  if (!supported) return explain(ios ? 'التنبيهات على iPhone تتطلب iOS 16.4 أو أحدث. أبقِ هذه الصفحة مفتوحة.' : 'متصفحك لا يدعم الإشعارات. أبقِ هذه الصفحة مفتوحة.');
  if (Notification.permission === 'denied') return explain('التنبيهات محظورة من إعدادات جهازك. أبقِ هذه الصفحة مفتوحة.');

  const key = (s) => Uint8Array.from(atob((s + '='.repeat((4 - (s.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
  async function subscribe() {
    await navigator.serviceWorker.register('/sw.js');
    const reg = await navigator.serviceWorker.ready;
    const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key(root.dataset.vapid) });
    const r = await fetch(root.dataset.push, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(sub) });
    if (!r.ok) throw new Error('تعذر تفعيل الإشعارات.');
    btn.disabled = true;
    btn.textContent = 'التنبيهات مفعّلة ✓';
  }
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      // الإذن لا يُطلب إلا بضغطة العميل.
      if ((await Notification.requestPermission()) !== 'granted') throw new Error('لم تسمح بالتنبيهات. أبقِ الصفحة مفتوحة لمتابعة طلبك.');
      await subscribe();
    } catch (e) { note.textContent = e.message; btn.disabled = false; }
  });
  // من سمح سابقًا لا يُسأل ثانية: نشترك لهذا الطلب مباشرة.
  if (Notification.permission === 'granted') subscribe().catch(() => {});
})();
