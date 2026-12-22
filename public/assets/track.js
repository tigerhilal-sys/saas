'use strict';
(() => {
  const root = document.querySelector('[data-track]');
  const status = document.getElementById('status');
  const note = document.getElementById('push-note');
  const btn = document.getElementById('push-btn');
  const csrf = document.querySelector('meta[name=csrf-token]').content;
  let calls = Number(root.dataset.calls);

  async function poll() {
    try {
      const r = await fetch(root.dataset.track, { cache: 'no-store' });
      if (!r.ok) return;
      const d = await r.json();
      status.textContent = d.label;
      status.className = `status ${d.status}`;
      if (d.calls > calls) { navigator.vibrate?.([300, 150, 300, 150, 500]); }
      calls = d.calls;
      document.getElementById('rate')?.classList.toggle('hidden', !['ready', 'called', 'delivered'].includes(d.status));
      note.dataset.offline = '';
    } catch { note.textContent = 'انقطع الاتصال، سنعيد المحاولة…'; }
  }
  setInterval(() => { if (!document.hidden) poll(); }, 4000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });

  if (!btn) return;
  const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  const ios = /iPhone|iPad|iPod/.test(navigator.userAgent);
  if (!supported) {
    btn.classList.add('hidden');
    note.textContent = ios
      ? 'لتصلك الإشعارات على iPhone: اضغط زر المشاركة ثم «إضافة إلى الشاشة الرئيسية» وافتح الأيقونة. أو أبقِ هذه الصفحة مفتوحة.'
      : 'متصفحك لا يدعم الإشعارات. أبقِ هذه الصفحة مفتوحة.';
    return;
  }
  const key = (s) => Uint8Array.from(atob((s + '='.repeat((4 - (s.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      if ((await Notification.requestPermission()) !== 'granted') throw new Error('لم تسمح بالإشعارات. أبقِ الصفحة مفتوحة.');
      await navigator.serviceWorker.register('/sw.js');
      const reg = await navigator.serviceWorker.ready;
      const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key(root.dataset.vapid) });
      const r = await fetch(root.dataset.push, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(sub) });
      if (!r.ok) throw new Error('تعذر تفعيل الإشعارات.');
      btn.textContent = 'الإشعارات مفعّلة ✓';
    } catch (e) { note.textContent = e.message; btn.disabled = false; }
  });
})();
