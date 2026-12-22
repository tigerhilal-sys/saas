// اختبار متصفح كامل ضد خادم محلي. التشغيل والمتطلبات في docs/TEST_REPORT.md.
// المتغيرات: BASE, ADMIN_EMAIL, ADMIN_PASSWORD, SHOTS (مجلد اللقطات), LOG (سجل Laravel لقراءة رمز التحقق)
const { chromium, devices } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');

const BASE = process.env.BASE || 'http://127.0.0.1:8000';
const SHOTS = process.env.SHOTS || 'storage/e2e';
const LOG = process.env.LOG || 'storage/logs/laravel.log';
const stamp = Date.now().toString().slice(-7);
const email = `e2e${stamp}@example.test`;
const results = [];
const problems = [];

const pages = [];
const check = async (name, fn) => {
  try { await fn(); results.push(['PASS', name]); }
  catch (e) {
    // عند الفشل: رسائل الخطأ الظاهرة في الصفحات المفتوحة تساعد على التشخيص.
    const seen = [];
    for (const p of pages) {
      const t = await p.locator('.alert.error, .field .error, .err').allInnerTexts().catch(() => []);
      if (t.length) seen.push(`${p.url()}: ${t.join(' / ')}`);
    }
    results.push(['FAIL', name, e.message.split('\n')[0], seen.join(' | ')]);
  }
};
const assert = (v, msg) => { if (!v) throw new Error(msg); };

function totp(secret) {
  const bits = [...secret].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const msg = Buffer.alloc(8);
  msg.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const h = crypto.createHmac('sha1', key).update(msg).digest();
  const o = h[19] & 15;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0');
}

function watch(page, label) {
  page.on('console', (m) => {
    // أخطاء HTTP المتعمدة (422/419/انقطاع) تظهر في الطرفية؛ نلتقط ما عداها.
    if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) problems.push(`${label}: ${m.text()}`);
  });
  page.on('pageerror', (e) => problems.push(`${label}: ${e.message}`));
  page.on('response', (r) => { if (r.status() >= 500) problems.push(`${label}: ${r.status()} ${r.url()}`); });
}

const noOverflow = async (page) => {
  const extra = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  assert(extra <= 1, `تمرير أفقي ${extra}px في ${page.url()}`);
};
const shot = (page, name, full = false) => page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: full });

(async () => {
  fs.mkdirSync(SHOTS, { recursive: true });
  const browser = await chromium.launch();
  const ctx = async (label, options) => {
    const c = await browser.newContext({ locale: 'ar-SA', timezoneId: 'Asia/Riyadh', ...options });
    const page = await c.newPage();
    watch(page, label);
    pages.push(page);
    return { c, page };
  };
  const desktop = { viewport: { width: 1366, height: 850 }, deviceScaleFactor: 2 };

  const admin = await ctx('admin', desktop);
  const owner = await ctx('owner', desktop);
  const iphone = await ctx('iphone', devices['iPhone 14']);
  const android = await ctx('android', devices['Pixel 7']);
  const screen = await ctx('screen', desktop);

  await check('لوحة المالك: كلمة مرور + إعداد TOTP', async () => {
    const p = admin.page;
    await p.goto(`${BASE}/admin/login`);
    await p.fill('[name=email]', process.env.ADMIN_EMAIL);
    await p.fill('[name=password]', process.env.ADMIN_PASSWORD);
    await p.click('button.btn');
    await p.waitForURL('**/admin/2fa');
    const secret = (await p.locator('body').innerText()).match(/\b[A-Z2-7]{32}\b/)[0];
    await p.fill('[name=code]', totp(secret));
    await p.click('form button.btn');
    await p.waitForURL(/\/admin$/);
  });

  await check('لوحة المالك: إضافة بوابة المحاكي واختبار استقبال Webhook', async () => {
    const p = admin.page;
    await p.goto(`${BASE}/admin/gateways`);
    if (await p.locator('select[name=driver] option[value=simulator]').count()) {
      await p.selectOption('select[name=driver]', 'simulator');
      await p.getByRole('button', { name: 'إضافة بوابة' }).click();
    }
    const card = p.locator('.card', { has: p.locator('h2') }).last();
    await card.locator('input[name^="keys[sandbox]"]').first().fill('local-sim-secret');
    await card.locator('input[name=is_enabled]').check();
    await card.locator('input[name=is_default]').check();
    await card.getByRole('button', { name: 'حفظ' }).click();
    await p.getByText('حُفظت إعدادات البوابة').waitFor();
    assert(!(await p.content()).includes('local-sim-secret'), 'ظهر المفتاح كاملًا');
    await p.getByRole('button', { name: 'اختبار استقبال Webhook' }).click();
    await p.getByText('اجتاز التحقق من التوقيع').waitFor({ timeout: 15000 });
    await shot(p, 'admin-gateways', true);
  });

  await check('لوحة المالك: نشر الأسعار من الإعدادات', async () => {
    const p = admin.page;
    await p.goto(`${BASE}/admin/settings`);
    await p.check('[name=pricing_published]');
    await p.locator('form[action$="/admin/settings"] button.btn').first().click();
    await p.getByText('حُفظت الإعدادات').waitFor();
  });

  await check('الصفحة التعريفية: حاسوب وهاتف بلا تمرير أفقي', async () => {
    await screen.page.goto(BASE);
    await shot(screen.page, 'landing-desktop', true);
    await iphone.page.goto(BASE);
    await noOverflow(iphone.page);
    await shot(iphone.page, 'landing-iphone');
  });

  await check('التسجيل والتحقق بالبريد من هاتف (iPhone محاكى)', async () => {
    const p = iphone.page;
    await p.goto(`${BASE}/register`);
    await noOverflow(p);
    for (const [k, v] of Object.entries({ name: `مقهى ${stamp}`, trade_name: `مقهى الواحة ${stamp.slice(-3)}`, branch_name: 'العليا', city: 'الرياض', owner_name: 'مالك تجريبي', email, phone: `05${stamp}9`, password: 'Secret123!', password_confirmation: 'Secret123!' })) {
      await p.fill(`[name=${k}]`, v);
    }
    await p.check('[name=terms]');
    await p.getByRole('button', { name: 'إنشاء الحساب' }).click();
    await p.waitForURL('**/verify');
    await new Promise((r) => setTimeout(r, 1500));
    const log = fs.readFileSync(LOG, 'utf8');
    const mail = log.slice(log.lastIndexOf(email));
    // متن الرسالة فقط: ترويسة Message-ID عشوائية وقد تحوي ستة أرقام متتالية.
    const body = mail.slice(mail.indexOf('Content-Transfer-Encoding')).replace(/=\r?\n/g, '');
    const code = body.match(/:[ \t](\d{6})\r?$/m)[1];
    await p.fill('[name=code]', code);
    await p.getByRole('button', { name: 'تحقق' }).click();
    await p.waitForURL(/\/app/);
    await noOverflow(p);
    await shot(p, 'dashboard-iphone');
  });

  await check('دخول المالك من الحاسوب', async () => {
    const p = owner.page;
    await p.goto(`${BASE}/login`);
    await p.fill('[name=email]', email);
    await p.fill('[name=password]', 'Secret123!');
    await p.locator('form button.btn').first().click();
    await p.waitForURL(/\/app/);
    await shot(p, 'dashboard-desktop');
  });

  let trackUrl; let screenUrl;
  await check('إنشاء طلب وظهور رابط QR للعميل', async () => {
    const p = owner.page;
    await p.goto(`${BASE}/app/orders`);
    await p.fill('form[data-reset] [name=number]', '42');
    await p.fill('form[data-reset] [name=phone]', '0551234567');
    await p.getByRole('button', { name: '＋ طلب جديد' }).click();
    await p.locator('#last-order:not(.hidden)').waitFor();
    await p.goto(await p.locator('#last-order').getAttribute('href'));
    trackUrl = await p.locator('.card a[target=_blank]').getAttribute('href');
    assert(await p.locator('img.qr').evaluate((i) => i.naturalWidth > 0), 'صورة QR لم تُحمّل');
    await p.goto(`${BASE}/app/screens`);
    screenUrl = await p.locator('a[href*="/screen/"]').first().getAttribute('href');
  });

  await check('صفحة العميل وشاشة النداء تتحدثان مباشرة عند النداء (Android محاكى)', async () => {
    await android.page.goto(trackUrl);
    await noOverflow(android.page);
    await screen.page.goto(screenUrl);
    const p = owner.page;
    await p.goto(`${BASE}/app/orders`);
    await p.getByRole('button', { name: 'بدء التجهيز' }).click();
    await p.getByRole('button', { name: 'جاهز' }).click();
    await p.getByRole('button', { name: '📣 نداء' }).click();
    await p.getByText('نودي الطلب 42').waitFor();
    await android.page.locator('#status.called').waitFor({ timeout: 12000 });
    await screen.page.locator('#called span', { hasText: '42' }).waitFor({ timeout: 10000 });
    await shot(android.page, 'customer-android');
    await shot(screen.page, 'call-screen');
    await shot(p, 'orders-desktop');
  });

  await check('إعادة النداء الفورية مرفوضة برسالة واضحة', async () => {
    const p = owner.page;
    await p.getByRole('button', { name: 'إعادة النداء' }).click();
    await p.getByText('نودي هذا الطلب قبل قليل').waitFor();
  });

  await check('صفحة العميل على iPhone محاكى مع تقييم', async () => {
    const p = iphone.page;
    await p.goto(trackUrl);
    await noOverflow(p);
    await shot(p, 'customer-iphone');
    await p.locator('label[for=s5]').click();
    await p.getByRole('button', { name: 'إرسال التقييم' }).click();
    await p.getByText('شكرًا لتقييمك').waitFor();
  });

  await check('انقطاع الاتصال: تنبيه، لا ضياع صامت، ثم تعافٍ', async () => {
    const p = owner.page;
    await p.goto(`${BASE}/app/orders`);
    await owner.c.setOffline(true);
    await p.locator('.offline').waitFor();
    await p.fill('form[data-reset] [name=number]', '43');
    await p.getByRole('button', { name: '＋ طلب جديد' }).click();
    await p.getByText('لم تُرسل العملية').waitFor();
    assert((await p.inputValue('form[data-reset] [name=number]')) === '43', 'ضاع الرقم المكتوب');
    await owner.c.setOffline(false);
    await p.locator('.offline').waitFor({ state: 'detached' });
    await p.getByRole('button', { name: '＋ طلب جديد' }).click();
    await p.getByText('أنشئ الطلب 43').waitFor();
    await screen.c.setOffline(true);
    await screen.page.locator('#off:not(.hidden)').waitFor({ timeout: 8000 });
    await screen.c.setOffline(false);
    await screen.page.locator('#off.hidden').waitFor({ state: 'attached', timeout: 8000 });
  });

  await check('حماية CSRF: طلب بلا رمز يُرفض', async () => {
    const r = await owner.c.request.post(`${BASE}/app/orders`, { form: { branch: '1' }, maxRedirects: 0 });
    assert(r.status() === 419, `الحالة ${r.status()}`);
    const a = await admin.c.request.post(`${BASE}/admin/settings`, { form: { trial_days: '1' }, maxRedirects: 0 });
    assert(a.status() === 419, `لوحة المالك: الحالة ${a.status()}`);
  });

  await check('الاشتراك: دفع فاشل ثم ناجح عبر المحاكي وفاتورة', async () => {
    const p = owner.page;
    const subscribe = async () => {
      await p.goto(`${BASE}/app/billing`);
      await p.getByRole('button', { name: /^اشترك — شهري/ }).nth(1).click();
      await p.waitForURL('**/billing/simulator/**');
    };
    await subscribe();
    await p.getByRole('button', { name: 'محاكاة دفع فاشل' }).click();
    await p.waitForURL('**/app/billing');
    assert((await p.locator('h2 .badge').innerText()).includes('تجر'), 'تغيرت الحالة بعد فشل الدفع');
    await subscribe();
    await p.getByRole('button', { name: 'محاكاة دفع ناجح' }).click();
    await p.waitForURL('**/app/billing');
    await p.getByRole('link', { name: 'عرض' }).first().waitFor();
    await shot(p, 'billing', true);
    await p.getByRole('link', { name: 'عرض' }).first().click();
    await p.waitForURL('**/invoices/**');
    await shot(p, 'invoice', true);
  });

  await check('عزل الفروع على الخادم وإخراج الموظف المعطل (متصفحان منفصلان)', async () => {
    const p = owner.page;
    await p.goto(`${BASE}/app/branches`);
    const first = (await p.locator('form[action*="/app/branches/"]').first().getAttribute('action')).split('/').pop();
    const add = p.locator('form[action$="/app/branches"]');
    await add.locator('[name=name]').fill('فرع الشمال');
    await add.locator('[name=city]').fill('الرياض');
    await add.getByRole('button', { name: 'إضافة' }).click();
    await p.getByText('أضيف الفرع').waitFor();
    const second = (await p.locator('form[action*="/app/branches/"]').nth(1).getAttribute('action')).split('/').pop();

    await p.goto(`${BASE}/app/orders?branch=${second}`);
    await p.fill('form[data-reset] [name=number]', '777');
    await p.getByRole('button', { name: '＋ طلب جديد' }).click();
    await p.locator('#last-order:not(.hidden)').waitFor();
    const otherOrder = (await p.locator('#last-order').getAttribute('href')).split('/').pop();

    const managerEmail = `mgr${stamp}@example.test`;
    await p.goto(`${BASE}/app/staff`);
    const form = p.locator('form[action$="/app/staff"]');
    await form.locator('[name=name]').fill('مدير الفرع الأول');
    await form.locator('[name=email]').fill(managerEmail);
    await form.locator('[name=password]').fill('Secret123!');
    await form.locator('[name=role]').selectOption('manager');
    await form.locator('[name=branch_id]').selectOption(first);
    await form.getByRole('button', { name: 'إضافة' }).click();
    await p.getByText('أضيف الموظف').waitFor();

    const manager = await ctx('manager', desktop);
    const m = manager.page;
    await m.goto(`${BASE}/login`);
    await m.fill('[name=email]', managerEmail);
    await m.fill('[name=password]', 'Secret123!');
    await m.locator('form button.btn').first().click();
    await m.waitForURL(/\/app/);

    // طلبات مباشرة من جلسة المدير، خارج الواجهة.
    const token = await m.locator('input[name=_token]').first().inputValue();
    const call = (method, url, data) => manager.c.request.fetch(BASE + url, {
      method, data, maxRedirects: 0, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token },
    }).then((r) => r.status());
    for (const [method, url, data, expected] of [
      ['GET', `/app/orders?branch=${second}`, undefined, 404],
      ['GET', `/app/orders/board?branch=${second}`, undefined, 404],
      ['GET', `/app/reports?branch=${second}`, undefined, 404],
      ['GET', `/app/orders/${otherOrder}`, undefined, 404],
      ['POST', `/app/orders/${otherOrder}/status`, { status: 'cancelled' }, 404],
      ['POST', `/app/orders/${otherOrder}/call`, {}, 404],
      ['POST', '/app/orders', { branch: second }, 404],
      ['POST', `/app/branches/${second}`, { name: 'x', city: 'x' }, 404],
      ['POST', '/app/staff', { name: 'n', email: `z${stamp}@example.test`, password: 'Secret123!', role: 'cashier', branch_id: second }, 422],
      ['POST', '/app/staff', { name: 'n', email: `y${stamp}@example.test`, password: 'Secret123!', role: 'manager' }, 422],
      ['GET', '/app/billing', undefined, 403],
      ['GET', `/app/orders?branch=${first}`, undefined, 200],
    ]) {
      const got = await call(method, url, data);
      assert(got === expected, `${method} ${url}: ${got} بدل ${expected}`);
    }
    await m.goto(`${BASE}/app/branches`);
    assert(!(await m.content()).includes('فرع الشمال'), 'ظهر الفرع الثاني للمدير');
    await noOverflow(m);
    await shot(m, 'manager-branch', true);

    await p.goto(`${BASE}/app/staff`);
    const row = p.locator('tr', { hasText: managerEmail });
    await row.locator('[name=is_active]').uncheck();
    await row.getByRole('button', { name: 'حفظ' }).click();
    await p.getByText('حُفظ.').waitFor();
    assert((await call('GET', '/app/orders/board')) === 401, 'بقيت جلسة المدير بعد تعطيله');
    await m.goto(`${BASE}/app/orders`);
    assert(m.url().endsWith('/login'), `لم يخرج المدير: ${m.url()}`);
    await manager.c.close();
    pages.splice(pages.indexOf(m), 1);
  });

  await check('أنظمة الكاشير: المالك يربط، وإعدادات المنصة لا تكشف المفاتيح', async () => {
    const p = owner.page;
    await p.goto(`${BASE}/app/pos?provider=custom`);
    const card = p.locator('.card', { has: p.locator('h3', { hasText: 'Custom POS API' }) }).last();
    await card.getByRole('button', { name: 'إنشاء الاتصال' }).click();
    await p.getByText('انسخه الآن').waitFor();
    const key = (await p.locator('code.secret').first().innerText()).trim();
    assert(await p.getByText('بانتظار اختبار ناجح').first().isVisible(), 'ادّعى الاتصال قبل أي طلب');
    const ping = await owner.c.request.get(`${BASE}/api/v1/pos/ping`, { headers: { Authorization: `Bearer ${key}` } });
    assert(ping.status() === 200, `ping ${ping.status()}`);
    await p.reload();
    assert((await p.content()).includes('أصبح متصلًا'), 'لم يُسجل الاتصال في السجل');
    assert(!(await p.content()).includes(key), 'المفتاح ظاهر بعد المرة الأولى');
    await shot(p, 'pos-owner', true);
    await admin.page.goto(`${BASE}/admin/pos`);
    assert(!(await admin.page.content()).includes(key), 'المفتاح ظاهر لمالك المنصة');
    await shot(admin.page, 'pos-admin', true);
  });

  await check('كل صفحات المنشأة على الهاتف بلا تمرير أفقي', async () => {
    const p = iphone.page;
    for (const path of ['/app', '/app/orders', '/app/kitchen', '/app/screens', '/app/branches', '/app/staff', '/app/pos', '/app/qr', '/app/identity', '/app/reports', '/app/ratings', '/app/billing', '/app/account']) {
      await p.goto(BASE + path);
      await noOverflow(p);
    }
    await p.goto(`${BASE}/app/orders`);
    await shot(p, 'orders-iphone', true);
  });

  await check('لوحة المالك: كل الصفحات، ولا تظهر أرقام الطلبات أو الجوالات', async () => {
    const p = admin.page;
    for (const path of ['', '/tenants', '/subscriptions', '/plans', '/payments', '/invoices', '/gateways', '/pos', '/revenue', '/settings', '/audit']) {
      await p.goto(`${BASE}/admin${path}`);
      assert(!p.url().endsWith('/login'), `لم تُفتح ${path || '/'}: أعيد التوجيه لصفحة الدخول`);
      const html = await p.content();
      assert(!html.includes(trackUrl.split('/').pop()), `رمز تتبع ظاهر في ${path}`);
      assert(!html.includes('551234567'), `جوال عميل ظاهر في ${path}`);
      if (path === '') await shot(p, 'admin-dashboard', true);
      if (path === '/tenants') await shot(p, 'admin-tenants', true);
    }
  });

  await browser.close();
  if (problems.length) results.push(['FAIL', 'لا أخطاء JavaScript أو CSP أو 5xx', [...new Set(problems)].slice(0, 8).join(' | ')]);
  else results.push(['PASS', 'لا أخطاء JavaScript أو CSP أو 5xx']);
  for (const r of results) console.log(r.join('  '));
  process.exit(results.some((r) => r[0] === 'FAIL') ? 1 : 0);
})();
