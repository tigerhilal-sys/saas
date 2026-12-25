'use strict';
(() => {
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {});

  const box = document.getElementById('install');
  if (!box) return;
  const KEY = 'hc-install'; // 'installed' أو وقت الرفض
  const read = () => { try { return localStorage.getItem(KEY); } catch { return null; } };
  const save = (v) => { try { localStorage.setItem(KEY, v); } catch { /* تصفح خاص */ } };
  if (window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true) { save('installed'); return; }
  const saved = read();
  if (saved === 'installed' || (saved && Date.now() - Number(saved) < 30 * 864e5)) return;

  const show = (id) => { document.getElementById(id).classList.remove('hidden'); box.classList.remove('hidden'); };
  const hide = (value) => { save(value); box.classList.add('hidden'); };
  const ua = navigator.userAgent;
  const ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  if (ios) {
    const safari = /Safari\//.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|GSA\/|Instagram|FBAN|FBAV|Snapchat|Line\/|Twitter|TikTok|musical_ly/.test(ua);
    show(safari ? 'install-ios' : 'install-safari');
  }

  // المتصفحات التي تدعم التثبيت المباشر تطلق هذا الحدث؛ غيرها لا يظهر له شيء.
  let prompt = null;
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); prompt = e; show('install-btn'); });
  window.addEventListener('appinstalled', () => hide('installed'));
  document.getElementById('install-btn').addEventListener('click', async () => {
    if (!prompt) return;
    prompt.prompt();
    const { outcome } = await prompt.userChoice;
    prompt = null;
    hide(outcome === 'accepted' ? 'installed' : String(Date.now()));
  });
  document.getElementById('install-later').addEventListener('click', () => hide(String(Date.now())));
})();
