'use strict';
(() => {
  // صفحة أُعيدت من ذاكرة المتصفح (زر الرجوع) قد تحمل جلسة قديمة.
  window.addEventListener('pageshow', (e) => { if (e.persisted) location.reload(); });
  const form = document.querySelector('form[data-auto]');
  if (!form) return;
  const button = form.querySelector('button');
  button.disabled = true; // نقرة أثناء الإرسال لا ترسل مرتين
  setTimeout(() => { button.disabled = false; }, 8000);
  form.requestSubmit();
})();
