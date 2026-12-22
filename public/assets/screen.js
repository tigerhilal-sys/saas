'use strict';
(() => {
  const root = document.querySelector('[data-screen]');
  const called = document.getElementById('called');
  const prep = document.getElementById('preparing');
  const soundBtn = document.getElementById('sound');
  let seen = null;
  let audio = null;

  soundBtn.addEventListener('click', () => { audio = new AudioContext(); soundBtn.classList.add('hidden'); });
  const beep = () => {
    if (!audio) return;
    [880, 1175].forEach((f, i) => {
      const o = audio.createOscillator(); const g = audio.createGain();
      o.frequency.value = f; o.connect(g); g.connect(audio.destination);
      g.gain.setValueAtTime(0.3, audio.currentTime + i * 0.25);
      g.gain.exponentialRampToValueAtTime(0.001, audio.currentTime + i * 0.25 + 0.4);
      o.start(audio.currentTime + i * 0.25); o.stop(audio.currentTime + i * 0.25 + 0.4);
    });
  };
  const chip = (text, cls) => Object.assign(document.createElement('span'), { textContent: text, className: cls || '' });

  async function poll() {
    try {
      const r = await fetch(root.dataset.screen, { cache: 'no-store' });
      if (!r.ok) throw new Error();
      const d = await r.json();
      const keys = new Set(d.called.map((o) => o.key));
      const fresh = seen ? d.called.filter((o) => o.called && !seen.has(o.key)) : [];
      called.replaceChildren(...d.called.map((o) => chip(o.n, fresh.includes(o) ? 'new' : '')));
      prep.replaceChildren(...d.preparing.map((n) => chip(n)));
      if (fresh.length) beep();
      seen = keys;
      document.getElementById('off').classList.add('hidden');
    } catch { document.getElementById('off').classList.remove('hidden'); }
  }
  poll();
  setInterval(poll, 3000);
})();
