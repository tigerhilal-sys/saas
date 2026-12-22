'use strict';
(() => {
  const $ = (s, r = document) => r.querySelector(s);
  const csrf = $('meta[name=csrf-token]')?.content;

  const toast = (text, kind = 'ok') => {
    $('.toast')?.remove();
    const el = Object.assign(document.createElement('div'), { className: `alert toast ${kind}`, textContent: text });
    el.setAttribute('role', 'status');
    document.body.append(el);
    setTimeout(() => el.remove(), 5000);
  };

  const offline = (on) => {
    let el = $('.offline');
    if (on && !el) {
      el = Object.assign(document.createElement('div'), { className: 'offline', textContent: 'انقطع الاتصال… تتم إعادة المحاولة' });
      document.body.append(el);
    } else if (!on) el?.remove();
  };
  window.addEventListener('offline', () => offline(true));
  window.addEventListener('online', () => { offline(false); refresh(); });

  const board = $('[data-poll]');
  let busy = 0;
  async function refresh() {
    if (!board || busy || document.hidden) return;
    try {
      const r = await fetch(board.dataset.poll, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, redirect: 'manual' });
      if (!r.ok) { if (r.type === 'opaqueredirect' || [401, 402, 419].includes(r.status)) location.reload(); return; }
      const html = await r.text();
      if (!busy && !board.contains(document.activeElement)) board.innerHTML = html;
      offline(false);
    } catch { offline(true); }
  }
  if (board) { setInterval(refresh, 4000); document.addEventListener('visibilitychange', refresh); }

  document.addEventListener('submit', async (e) => {
    const form = e.target;
    const btn = e.submitter;
    if (form.dataset.confirm && !confirm(form.dataset.confirm)) { e.preventDefault(); return; }
    if (!form.hasAttribute('data-ajax')) {
      if (form.method === 'post') setTimeout(() => { if (btn) btn.disabled = true; }, 0);
      return;
    }
    e.preventDefault();
    if (btn) btn.disabled = true;
    busy++;
    try {
      const r = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf } });
      const data = await r.json().catch(() => ({}));
      if (r.status === 419 || r.status === 401) return location.reload();
      if (!r.ok) toast(data.message || 'تعذر تنفيذ العملية.', 'error');
      else {
        if (data.message) toast(data.message);
        if (form.hasAttribute('data-reset')) {
          form.reset();
          toast(`أنشئ الطلب ${data.number}`);
          const link = $('#last-order');
          if (link) { link.href = data.url; link.textContent = `QR للعميل — الطلب ${data.number}`; link.classList.remove('hidden'); }
        }
      }
    } catch { offline(true); toast('لم تُرسل العملية: لا يوجد اتصال.', 'error'); }
    finally { busy--; if (btn) btn.disabled = false; document.activeElement?.blur(); refresh(); }
  });

  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-menu]')) $('.side').classList.toggle('open');
    if (e.target.closest('[data-print]')) window.print();
  });
  document.addEventListener('change', (e) => { if (e.target.matches('[data-submit]')) e.target.form.submit(); });
})();
