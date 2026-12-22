// الصفحة التعريفية: تجربة النداء (محاكاة محلية) وظهور الأقسام عند التمرير.
(() => {
  const demo = document.querySelector('.lp-demo');
  if (demo) {
    const steps = [
      { state: 'received', button: 'ابدأ التجهيز', status: 'استلمنا طلبك' },
      { state: 'preparing', button: 'نداء العميل', status: 'طلبك قيد التجهيز' },
      { state: 'called', button: 'تم التسليم', status: 'طلبك جاهز، تفضّل بالاستلام' },
      { state: 'delivered', button: 'أعد التجربة', status: 'بالهناء والعافية. كيف كانت تجربتك؟' },
    ];
    const button = demo.querySelector('.lp-demo-next');
    const status = demo.querySelector('.lp-cust-status');
    const marks = demo.querySelectorAll('.lp-track li');
    const sound = demo.querySelector('.lp-demo-sound');
    let index = 0;
    let audio;

    const chime = () => {
      if (!sound.checked || !window.AudioContext) return;
      audio = audio || new AudioContext();
      [880, 1175].forEach((frequency, i) => {
        const osc = audio.createOscillator();
        const gain = audio.createGain();
        const at = audio.currentTime + i * 0.18;
        osc.frequency.value = frequency;
        gain.gain.setValueAtTime(0.2, at);
        gain.gain.exponentialRampToValueAtTime(0.001, at + 0.35);
        osc.connect(gain).connect(audio.destination);
        osc.start(at);
        osc.stop(at + 0.4);
      });
    };

    const render = () => {
      const step = steps[index];
      demo.dataset.state = step.state;
      button.textContent = step.button;
      status.textContent = step.status;
      marks.forEach((mark, i) => mark.classList.toggle('on', i <= index));
    };

    button.addEventListener('click', () => {
      index = (index + 1) % steps.length;
      demo.classList.remove('sent');
      void demo.offsetWidth; // يعيد تشغيل حركة الإرسال
      demo.classList.add('sent');
      render();
      if (steps[index].state === 'called') {
        chime();
        if (navigator.vibrate) navigator.vibrate([180, 80, 180]);
      }
    });
    render();
    button.disabled = false;
  }

  // تُخفى فقط العناصر التي ما زالت أسفل الشاشة، فلا يختفي شيء إن تعطل السكربت.
  if ('IntersectionObserver' in window && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    const observer = new IntersectionObserver((entries) => entries.forEach((entry) => {
      if (!entry.isIntersecting) return;
      entry.target.classList.add('lp-show');
      entry.target.classList.remove('lp-hide');
      observer.unobserve(entry.target);
    }), { rootMargin: '0px 0px -8% 0px' });
    document.querySelectorAll('.lp-head,.lp-flow li,.lp-screens figure,.lp-bento article,.lp-split>*,.lp-compare>div,.lp-demo').forEach((el) => {
      if (el.getBoundingClientRect().top > window.innerHeight) {
        el.classList.add('lp-hide');
        observer.observe(el);
      }
    });
    window.addEventListener('beforeprint', () => document.querySelectorAll('.lp-hide').forEach((el) => el.classList.remove('lp-hide')));
  }
})();
