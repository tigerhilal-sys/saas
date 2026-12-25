// رحلة العميل: رمز الستاند، التثبيت، الإشعارات، العودة بعد الاستلام، والتزامن.
// ضد خادم محلي فقط: PHP_CLI_SERVER_WORKERS=8 php artisan serve --no-reload  و  php artisan queue:work
// المحاكى هنا: أجهزة Chromium بهوية iPhone/Android، وإذن الإشعارات واشتراك Push مزيفان.
const { chromium, devices, request } = require('playwright');
const { execSync } = require('child_process');
const crypto = require('crypto');
const http = require('http');
const fs = require('fs');

const BASE = process.env.BASE || 'http://127.0.0.1:8000';
const SHOTS = process.env.SHOTS || 'storage/e2e';
const env = Object.fromEntries(fs.readFileSync('.env', 'utf8').split('\n').filter((l) => /^[A-Z_]+=/.test(l))
  .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).replace(/^"|"$/g, '')]));
const results = [];
const problems = [];
const assert = (v, msg) => { if (!v) throw new Error(msg); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const check = async (name, fn) => {
  try { const note = await fn(); results.push(['PASS', name, note || '']); }
  catch (e) { results.push(['FAIL', name, e.message.split('\n')[0]]); }
};
const sql = (query) => execSync(`psql -h ${env.DB_HOST || '127.0.0.1'} -U ${env.DB_OWNER_USERNAME} -d ${env.DB_DATABASE} -tAF'|' -c ${JSON.stringify(query)}`,
  { env: { ...process.env, PGPASSWORD: env.DB_OWNER_PASSWORD } }).toString().trim();
const artisan = (cmd) => execSync(`php artisan ${cmd}`, { stdio: 'pipe' });
const b64u = (buf) => Buffer.from(buf).toString('base64url');

// ===== خدمة دفع محلية: تستقبل ما يرسله الخادم وتفك تشفيره كما يفعل الجهاز (RFC 8291) =====
const device = crypto.createECDH('prime256v1'); device.generateKeys();
const authSecret = crypto.randomBytes(16);
const received = [];
const hmac = (key, data) => crypto.createHmac('sha256', key).update(data).digest();
function decrypt(body) {
  const salt = body.subarray(0, 16);
  const keyLength = body[20];
  const serverKey = body.subarray(21, 21 + keyLength);
  const data = body.subarray(21 + keyLength);
  const ikm = hmac(hmac(authSecret, device.computeSecret(serverKey)), Buffer.concat([Buffer.from('WebPush: info\0'), device.getPublicKey(), serverKey, Buffer.from([1])]));
  const prk = hmac(salt, ikm);
  const cek = hmac(prk, Buffer.from('Content-Encoding: aes128gcm\0\x01')).subarray(0, 16);
  const nonce = hmac(prk, Buffer.from('Content-Encoding: nonce\0\x01')).subarray(0, 12);
  const gcm = crypto.createDecipheriv('aes-128-gcm', cek, nonce);
  gcm.setAuthTag(data.subarray(data.length - 16));
  const plain = Buffer.concat([gcm.update(data.subarray(0, data.length - 16)), gcm.final()]);
  return plain.subarray(0, plain.lastIndexOf(2)).toString('utf8');
}
const pushService = http.createServer((req, res) => {
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    if (req.url === '/gone') { res.writeHead(410).end(); return; }
    received.push({ url: req.url, headers: req.headers, payload: decrypt(Buffer.concat(chunks)) });
    res.writeHead(201).end();
  });
});

(async () => {
  fs.mkdirSync(SHOTS, { recursive: true });
  artisan('cache:clear');
  const shop = JSON.parse(execSync('php tests/e2e/experience-setup.php').toString());
  await new Promise((r) => pushService.listen(9477, '127.0.0.1', r));
  const stand = `${BASE}/q/${shop.stand}`;
  const browser = await chromium.launch({ channel: 'chromium' }); // النسخة المصغّرة لا تدعم الإشعارات
  const open = async (label, options, init) => {
    const c = await browser.newContext({ locale: 'ar-SA', timezoneId: 'Asia/Riyadh', ...options });
    if (init) await c.addInitScript(init);
    const page = await c.newPage();
    page.on('pageerror', (e) => problems.push(`${label}: ${e.message}`));
    page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) problems.push(`${label}: ${m.text()}`); });
    page.on('response', (r) => { if (r.status() >= 500) problems.push(`${label}: ${r.status()} ${r.url()}`); });
    return { c, page };
  };
  const shot = (page, name) => page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: true });
  const invoice = async (id, number) => {
    const r = await fetch(`${BASE}/api/v1/pos/orders`, {
      method: 'POST', headers: { Authorization: `Bearer ${shop.key}`, 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ external_id: id, number }),
    });
    assert([200, 201].includes(r.status), `POS ${r.status}`);
    return r.json();
  };

  const cashier = await open('cashier', { viewport: { width: 1280, height: 820 } });
  await cashier.page.goto(`${BASE}/login`);
  await cashier.page.fill('[name=email]', shop.email);
  await cashier.page.fill('[name=password]', shop.password);
  await cashier.page.locator('form button.btn').first().click();
  await cashier.page.waitForURL(/\/app/);
  await cashier.page.goto(`${BASE}/app/orders`);
  const staff = async (path, data = {}) => {
    const status = await cashier.page.evaluate(async ([p, d]) => (await fetch(p, {
      method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
      body: JSON.stringify(d), redirect: 'manual',
    })).status, [path, data]);
    assert(status < 400, `${path} → ${status}`);
  };
  const orderId = (number) => sql(`select id from orders where tenant_id='${shop.tenant}' and number='${number}'`);
  const move = (number, status) => staff(`/app/orders/${orderId(number)}/status`, { status });
  const call = (number) => staff(`/app/orders/${orderId(number)}/call`);
  const session = (number) => sql(`select s.status from qr_sessions s join orders o on o.id=s.order_id where o.tenant_id='${shop.tenant}' and o.number='${number}' order by s.id desc limit 1`);

  const a = await open('A-iphone', devices['iPhone 14']);
  const b = await open('B-android', devices['Pixel 7'], () => {
    window.__permission = localStorage.getItem('e2e-permission') || 'default';
    Object.defineProperty(Notification, 'permission', { get: () => window.__permission });
    Notification.requestPermission = async () => { window.__permission = 'granted'; localStorage.setItem('e2e-permission', 'granted'); return 'granted'; };
    PushManager.prototype.subscribe = async () => ({ toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/fcm/send/e2e-b', keys: { p256dh: 'k', auth: 'a' } }) });
  });
  const c = await open('C-android', devices['Pixel 7'], () => {
    Object.defineProperty(Notification, 'permission', { get: () => 'default' });
    Notification.requestPermission = async () => 'denied';
  });

  await check('الزبون الأول (iPhone): مسح خلال المهلة يربطه بطلبه، والمهلة 20 ثانية', async () => {
    await invoice('A', '101');
    assert(sql(`select round(extract(epoch from expires_at-created_at)) from qr_sessions where tenant_id='${shop.tenant}'`) === '20', 'المهلة ليست 20');
    await a.page.goto(stand);
    await a.page.waitForURL(/\/t\//);
    assert((await a.page.locator('.bignum').innerText()) === '101', 'ربط بطلب آخر');
    assert(session('101') === 'claimed', session('101'));
    await shot(a.page, 'x1-iphone-tracking');
  });

  await check('الزبون الثاني (Android): فاتورة جديدة تربطه بطلبه ولا تمس الأول', async () => {
    await invoice('B', '102');
    await b.page.goto(stand);
    await b.page.waitForURL(/\/t\//);
    assert((await b.page.locator('.bignum').innerText()) === '102', 'ربط بطلب آخر');
    await a.page.reload();
    assert((await a.page.locator('.bignum').innerText()) === '101', 'تأثر الأول');
  });

  await check('الزبون الثالث: انتهت المهلة (ساعة حقيقية) فلا ربط، والطلب باقٍ ويُنادى', async () => {
    await cashier.page.goto(`${BASE}/app/experience`);
    await cashier.page.fill('[name=qr_window]', '5');
    await cashier.page.getByRole('button', { name: 'حفظ' }).click();
    await cashier.page.getByText('حُفظت إعدادات تجربة العميل').waitFor();
    await shot(cashier.page, 'x0-settings');
    await cashier.page.goto(`${BASE}/app/orders`);
    await invoice('C', '103');
    await sleep(6000);
    await c.page.goto(stand);
    await sleep(1500);
    assert(!c.page.url().includes('/t/'), 'رُبط بعد المهلة');
    assert(session('103') === 'expired', session('103'));
    assert(sql(`select status from orders where tenant_id='${shop.tenant}' and number='103'`) === 'received', 'تغيرت حالة الطلب');
    await shot(c.page, 'x2-expired');
    await call('103');
    const screen = await (await fetch(`${BASE}/screen/${shop.screen}/data`)).json();
    assert(screen.called.some((o) => o.n === '103'), 'لم يظهر على شاشة النداء');
    await c.page.getByRole('textbox').fill('103'); // البحث برقم الطلب، وهو إعداد منفصل
    await c.page.getByRole('button', { name: 'تابع طلبي' }).click();
    await c.page.waitForURL(/\/t\//);
  });

  await check('manifest صالح وService Worker فعّال', async () => {
    const reg = await b.page.evaluate(async () => { const r = await navigator.serviceWorker.ready; return [r.scope, r.active?.state]; });
    assert(reg[0] === `${BASE}/`, reg[0]);
    const cdp = await b.c.newCDPSession(b.page);
    const manifest = await cdp.send('Page.getAppManifest');
    assert(manifest.url.includes('/manifest.webmanifest') && manifest.errors.length === 0, JSON.stringify(manifest.errors));
    const { installabilityErrors } = await cdp.send('Page.getInstallabilityErrors');
    const real = installabilityErrors.filter((e) => e.errorId !== 'in-incognito');
    assert(real.length === 0, JSON.stringify(real));
  });

  await check('تعليمات التثبيت: iPhone خطوات Safari، وAndroid زر التثبيت فقط عند دعمه، ولا تتكرر بعد «ليس الآن»', async () => {
    assert(await a.page.locator('#install-ios').isVisible(), 'لا خطوات على iPhone');
    assert(!(await a.page.locator('#install-btn').isVisible()), 'زر تثبيت على iPhone');
    assert(!(await a.page.locator('#push-btn').isVisible()), 'زر تنبيه لا يعمل في Safari');
    assert((await a.page.locator('#push-note').innerText()).includes('التطبيق المثبّت'), 'لا شرح');
    assert(!(await b.page.locator('#install-ios').isVisible()), 'تعليمات iPhone على Android');
    await b.page.evaluate(() => { const e = new Event('beforeinstallprompt', { cancelable: true }); e.prompt = () => {}; e.userChoice = Promise.resolve({ outcome: 'dismissed' }); window.dispatchEvent(e); });
    assert(await b.page.locator('#install-btn').isVisible(), 'لم يظهر زر التثبيت');
    await a.page.locator('#install-later').click();
    await a.page.reload();
    assert(!(await a.page.locator('#install').isVisible()), 'عادت بعد الرفض');
  });

  await check('داخل التطبيق المثبّت (محاكاة standalone): يظهر زر التنبيهات ويختفي التثبيت', async () => {
    const app = await open('installed', devices['iPhone 14'], () => {
      Object.defineProperty(navigator, 'standalone', { get: () => true });
      Object.defineProperty(Notification, 'permission', { get: () => 'default' });
    });
    await app.page.goto(a.page.url());
    assert(await app.page.locator('#push-btn').isVisible(), 'لا زر');
    assert(!(await app.page.locator('#install').isVisible()), 'بقيت بطاقة التثبيت');
    await app.c.close();
  });

  await check('رفض الإذن: رسالة واضحة والمتابعة تستمر', async () => {
    await c.page.locator('#push-btn').click();
    await c.page.getByText('لم تسمح بالتنبيهات').waitFor();
    await call('101');
    await a.page.locator('#status.called').waitFor({ timeout: 12000 });
  });

  await check('تسجيل اشتراك Push بضغطة العميل (اشتراك المتصفح مزيف)', async () => {
    assert(sql(`select count(*) from push_subscriptions where tenant_id='${shop.tenant}'`) === '0', 'سُجّل دون ضغطة');
    await b.page.locator('#push-btn').click();
    await b.page.getByText('التنبيهات مفعّلة').waitFor();
    assert(sql(`select count(*) from push_subscriptions where tenant_id='${shop.tenant}'`) === '1', 'لم يُحفظ');
  });

  await check('الخادم يرسل إشعار النداء مشفرًا وموقعًا بـVAPID إلى خدمة دفع محلية، ويحذف المنتهي', async () => {
    sql(`update push_subscriptions set endpoint='http://127.0.0.1:9477/device-b', public_key='${b64u(device.getPublicKey())}', auth_token='${b64u(authSecret)}' where tenant_id='${shop.tenant}'`);
    sql(`insert into push_subscriptions (tenant_id, order_id, endpoint, public_key, auth_token) select tenant_id, order_id, 'http://127.0.0.1:9477/gone', public_key, auth_token from push_subscriptions where tenant_id='${shop.tenant}'`);
    await call('102');
    for (let i = 0; i < 40 && !received.length; i++) await sleep(250);
    assert(received.length === 1, `وصل ${received.length}`);
    assert(received[0].headers.authorization.startsWith('vapid ') && received[0].headers.authorization.includes(env.VAPID_PUBLIC_KEY), 'توقيع VAPID');
    const payload = JSON.parse(received[0].payload);
    assert(payload.body === 'حاضر! طلبك جاهز، تفضل لاستلامه.' && payload.url.includes('/t/'), received[0].payload);
    await sleep(1000);
    assert(sql(`select count(*) from push_subscriptions where tenant_id='${shop.tenant}'`) === '1', 'بقي الاشتراك المنتهي');
    assert(sql(`select count(*) from notifications where tenant_id='${shop.tenant}' and status='sent'`) === '1', 'حالة الإشعار');
  });

  await check('Service Worker يعرض الإشعار عند وصول رسالة Push (محقونة بأداة المتصفح)', async () => {
    await b.c.grantPermissions(['notifications'], { origin: BASE });
    const cdp = await b.c.newCDPSession(b.page);
    let registration;
    cdp.on('ServiceWorker.workerRegistrationUpdated', (e) => { registration ??= e.registrations.find((r) => !r.isDeleted)?.registrationId; });
    await cdp.send('ServiceWorker.enable');
    for (let i = 0; i < 20 && !registration; i++) await sleep(250);
    await cdp.send('ServiceWorker.deliverPushMessage', { origin: BASE, registrationId: registration, data: received[0].payload });
    let shown = [];
    for (let i = 0; i < 20 && !shown.length; i++) {
      await sleep(250);
      shown = await b.page.evaluate(async () => (await (await navigator.serviceWorker.ready).getNotifications()).map((n) => `${n.title} | ${n.body}`));
    }
    assert(shown.some((s) => s.includes('حاضر! طلبك جاهز')), `المعروض: ${shown}`);
    return shown[0];
  });

  await check('لا توجيه أثناء التجهيز والنداء، ثم شكر وعودة خلال 3 ثوانٍ بعد التسليم', async () => {
    const url = b.page.url();
    await sleep(5000);
    assert(b.page.url() === url, 'وُجّه أثناء النداء');
    await move('102', 'delivered');
    await b.page.locator('#done:not(.hidden)').waitFor({ timeout: 12000 });
    const shownAt = Date.now();
    await shot(b.page, 'x3-thanks');
    await b.page.waitForURL(`${stand}/home`, { timeout: 8000 });
    const seconds = (Date.now() - shownAt) / 1000;
    assert(seconds >= 2 && seconds < 6, `${seconds}`);
    assert(!(await b.page.content()).includes('102'), 'بيانات الطلب السابق ظاهرة');
    await shot(b.page, 'x4-home');
    assert(a.page.url().includes('/t/') && (await a.page.locator('.bignum').innerText()) === '101', 'تأثر الأول');
    return `${seconds.toFixed(1)} ث`;
  });

  await check('لمس التقييم يوقف العودة، وبعد إرساله يعود للرئيسية', async () => {
    await move('101', 'delivered');
    await a.page.locator('#done:not(.hidden)').waitFor({ timeout: 12000 });
    await a.page.locator('label[for=s5]').click();
    await sleep(4500);
    assert(a.page.url().includes('/t/'), 'وُجّه أثناء التقييم');
    await a.page.getByRole('button', { name: 'إرسال التقييم' }).click();
    await a.page.waitForURL(`${stand}/home`);
    await a.page.getByText('شكرًا لتقييمك').waitFor();
    assert(sql(`select count(*) from orders where tenant_id='${shop.tenant}'`) === '3', 'حُذف طلب');
  });

  // ===== التزامن: طلبات HTTP متوازية فعلية على خادم متعدد العمليات =====
  await check('عشرة جوالات ترسل الربط في اللحظة نفسها: يفوز واحد فقط', async () => {
    artisan('cache:clear');
    await cashier.page.goto(`${BASE}/app/experience`);
    await cashier.page.fill('[name=qr_window]', '60');
    await cashier.page.getByRole('button', { name: 'حفظ' }).click();
    await cashier.page.getByText('حُفظت إعدادات تجربة العميل').waitFor();
    await cashier.page.goto(`${BASE}/app/orders`);
    await invoice('D', '104');
    const phones = [];
    for (let i = 0; i < 10; i++) {
      const api = await request.newContext();
      const html = await (await api.get(stand)).text();
      phones.push({ api, token: html.match(/name="_token" value="([^"]+)"/)[1], id: html.match(/name="session" value="([^"]+)"/)[1] });
    }
    const answers = await Promise.all(phones.map((p) => p.api.post(`${stand}/claim`, { form: { _token: p.token, session: p.id }, maxRedirects: 0 })));
    const winners = answers.filter((r) => (r.headers().location || '').includes('/t/')).length;
    assert(winners === 1, `الفائزون ${winners}: ${answers.map((r) => r.status())}`);
    assert(session('104') === 'claimed', session('104'));
  });

  await check('عشر فواتير متزامنة: عشرة طلبات بأرقام مختلفة وجلسة فعّالة واحدة', async () => {
    artisan('cache:clear');
    await Promise.all(Array.from({ length: 10 }, (_, i) => invoice(`P-${i}`)));
    assert(sql(`select count(*), count(distinct number) from orders where tenant_id='${shop.tenant}' and external_id like 'P-%'`) === '10|10', 'الطلبات');
    assert(sql(`select count(*) filter (where s.status='active'), count(*) from qr_sessions s join orders o on o.id=s.order_id where o.tenant_id='${shop.tenant}' and o.external_id like 'P-%'`) === '1|10', 'الجلسات');
  });

  await check('الفاتورة نفسها ثماني مرات متزامنة: طلب واحد وجلسة واحدة', async () => {
    artisan('cache:clear');
    await Promise.all(Array.from({ length: 8 }, () => invoice('SAME', '900')));
    assert(sql(`select count(*) from orders where tenant_id='${shop.tenant}' and external_id='SAME'`) === '1', 'تكرر الطلب');
    assert(sql(`select count(*) from qr_sessions s join orders o on o.id=s.order_id where o.tenant_id='${shop.tenant}' and o.external_id='SAME'`) === '1', 'تكررت الجلسة');
  });

  await check('لا أخطاء JavaScript أو CSP أو 5xx', async () => assert(problems.length === 0, problems.join(' ; ')));

  await browser.close();
  pushService.close();
  for (const [state, name, note] of results) console.log(state, name, note ? `— ${note}` : '');
  const failed = results.filter((r) => r[0] === 'FAIL').length;
  console.log(`${results.length - failed}/${results.length}`);
  process.exit(failed ? 1 : 0);
})();
