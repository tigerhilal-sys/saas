@extends('layouts.base')
@section('title', 'نداء العملاء ومتابعة الطلبات للمقاهي والمطاعم')
@section('body', 'lp')
@push('head')
<meta name="description" content="حاضر نداء: يتابع عميلك طلبه من جواله ويُنادى عند الجاهزية، بلا أجهزة نداء ولا تطبيق. تجربة مجانية {{ $trialDays }} يومًا.">
<meta name="theme-color" content="#FBF3E7">
<link rel="stylesheet" href="/assets/landing.css">
@endpush
@php
    $icons = [
        'bell' => '<path d="M6 8a6 6 0 1 1 12 0c0 7 3 7 3 9H3c0-2 3-2 3-9"/><path d="M10 21h4"/>',
        'screen' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'kitchen' => '<path d="M7 3v7M10 3v7M7 7h3M8.5 10v11"/><path d="M17 3c-2 1-3 4-3 7h3v11"/>',
        'plug' => '<path d="M9 3v5M15 3v5M6 8h12v3a6 6 0 0 1-12 0zM12 17v4"/>',
        'branch' => '<path d="M4 10l1.5-5h13L20 10M4 10h16M4 10v10h16V10M9 20v-6h6v6"/>',
        'chart' => '<path d="M4 20V4M4 20h16"/><path d="M8 16v-5M12 16V8M16 16v-7"/>',
        'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    ];
    $icon = fn (string $name) => new \Illuminate\Support\HtmlString(
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$icons[$name].'</svg>');
    // صيغة المعدود: واحد، مثنى، 3–10 جمع، 11 فأكثر مفرد منصوب.
    $count = fn (int $n, string $one, string $two, string $few, string $many) => match (true) {
        $n === 1 => $one, $n === 2 => $two, $n % 100 >= 3 && $n % 100 <= 10 => "$n $few", default => "$n $many",
    };
    $price = fn (int $halalas) => number_format($halalas / 100, $halalas % 100 ? 2 : 0);
@endphp
@section('root')
<header class="lp-nav">
  <div class="lp-wrap lp-nav-row">
    <a class="lp-logo" href="{{ route('home') }}"><img src="/assets/icon-192.png" alt="" width="36" height="36">حاضر نداء</a>
    <nav class="lp-links" aria-label="أقسام الصفحة">
      <a href="#how">كيف يعمل</a><a href="#try">جرّبها</a><a href="#screens">الشاشات</a><a href="#features">المزايا</a><a href="#pricing">الأسعار</a>
    </nav>
    <div class="lp-actions">
      <a class="lp-link" href="{{ route('login') }}">دخول</a>
      <a class="lp-btn lp-btn-sm lp-btn-primary" href="{{ route('register') }}">ابدأ مجانًا</a>
    </div>
  </div>
</header>

<main>
<section class="lp-hero">
  <svg class="lp-bean b1" viewBox="0 0 30 40" aria-hidden="true"><ellipse cx="15" cy="20" rx="14" ry="19"/><path d="M18 4C6 15 24 25 12 36"/></svg>
  <svg class="lp-bean b2" viewBox="0 0 30 40" aria-hidden="true"><ellipse cx="15" cy="20" rx="14" ry="19"/><path d="M18 4C6 15 24 25 12 36"/></svg>
  <svg class="lp-bean b3" viewBox="0 0 30 40" aria-hidden="true"><ellipse cx="15" cy="20" rx="14" ry="19"/><path d="M18 4C6 15 24 25 12 36"/></svg>
  <svg class="lp-bean b4" viewBox="0 0 30 40" aria-hidden="true"><ellipse cx="15" cy="20" rx="14" ry="19"/><path d="M18 4C6 15 24 25 12 36"/></svg>
  <div class="lp-wrap lp-hero-grid">
    <div class="lp-hero-text">
      <span class="lp-eyebrow"><i></i> للمقاهي والمطاعم · من منظومة حاضر</span>
      <h1>قهوته جاهزة؟<br><em>جوّاله يناديه.</em></h1>
      <p class="lp-lead">يمسح عميلك رمز QR، يتابع طلبه من جواله، ويُنادى لحظة الجاهزية. بلا أجهزة نداء تُشترى وتُشحن وتضيع، وبلا تطبيق يُحمَّل.</p>
      <div class="lp-cta">
        <a class="lp-btn lp-btn-primary lp-btn-lg" href="{{ route('register') }}">ابدأ مجانًا {{ $trialDays }} يومًا</a>
        <a class="lp-btn lp-btn-soft lp-btn-lg" href="#try">جرّبها الآن</a>
      </div>
      <ul class="lp-ticks">
        <li>{{ $icon('check') }} بلا بطاقة دفع</li>
        <li>{{ $icon('check') }} بلا خصم تلقائي</li>
        <li>{{ $icon('check') }} عربي بالكامل</li>
      </ul>
    </div>

    <div class="lp-stage" role="img" aria-label="مثال توضيحي: صفحة العميل على الجوال تتحول من قيد التجهيز إلى جاهز">
      <span class="lp-ring r1"></span><span class="lp-ring r2"></span><span class="lp-ring r3"></span>
      <div class="lp-phone">
        <div class="lp-notch"></div>
        <div class="lp-phone-head"><b>مقهى المثال</b><small>فرع العليا</small></div>
        <p class="lp-phone-label">رقم طلبك</p>
        <div class="lp-phone-num">27</div>
        <div class="lp-state">
          <div class="lp-state-a">قيد التجهيز</div>
          <div class="lp-state-b">جاهز · تفضّل بالاستلام</div>
        </div>
        <div class="lp-steps-mini"><i class="on"></i><i class="on"></i><i class="last"></i></div>
        <div class="lp-phone-btn">{{ $icon('bell') }} نبّهني عند الجاهزية</div>
      </div>
      <div class="lp-float lp-toast">
        <span class="lp-float-icon">{{ $icon('bell') }}</span>
        <span><b>طلبك رقم 27 جاهز</b><small>مقهى المثال · الآن</small></span>
      </div>
      <div class="lp-float lp-mini-screen"><small>شاشة النداء</small><div><b>27</b><span>24</span><span>23</span></div></div>
      <svg class="lp-cup" viewBox="0 0 140 204" aria-hidden="true">
        <path class="lp-steam" d="M52 42c-10-10 10-16 0-30"/><path class="lp-steam s2" d="M72 40c-10-10 10-18 0-34"/><path class="lp-steam s3" d="M92 42c-10-10 10-16 0-30"/>
        <rect class="lid" x="30" y="50" width="80" height="16" rx="7"/><rect class="lid" x="19" y="63" width="102" height="15" rx="7"/>
        <path class="body" d="M26 78h88l-10 113q-1 9-10 9H46q-9 0-10-9z"/>
        <path class="sleeve" d="M29 108h82l-5 56H34z"/>
        <circle class="label" cx="70" cy="136" r="21"/><text x="70" y="145">27</text>
      </svg>
      <p class="lp-caption">مثال توضيحي</p>
    </div>
  </div>
  <div class="lp-wrap">
    <dl class="lp-facts">
      <div><dt>أجهزة نداء تشتريها</dt><dd>0</dd></div>
      <div><dt>تطبيقات يحمّلها العميل</dt><dd>0</dd></div>
      <div><dt>{{ $trialDays <= 10 ? 'أيام' : 'يومًا' }} تجربة مجانية</dt><dd>{{ $trialDays }}</dd></div>
      <div><dt>ضغطة لنداء العميل</dt><dd>1</dd></div>
    </dl>
  </div>
</section>

<section class="lp-section" id="how">
  <div class="lp-wrap">
    <header class="lp-head"><span class="lp-kicker">كيف يعمل</span><h2>ثلاث خطوات من الكاشير إلى يد العميل</h2></header>
    <ol class="lp-flow">
      <li>
        <div class="lp-visual">
          <div class="lp-ticket"><small>طلب جديد</small><b>27</b><span>1 × لاتيه · 1 × كرواسون</span></div>
        </div>
        <h3><i>1</i> يدخل الطلب</h3>
        <p>من الكاشير تلقائيًا عبر الربط، أو بضغطة واحدة من لوحة الموظف.</p>
      </li>
      <li>
        <div class="lp-visual">
          <img class="lp-qr" src="{{ \App\Http\Controllers\Tenant\ManageController::qrSvg(route('register')) }}" alt="رمز QR يفتح صفحة التسجيل" width="130" height="130">
        </div>
        <h3><i>2</i> يمسح العميل الرمز</h3>
        <p>تفتح صفحة طلبه في المتصفح، فيجلس أو يتجوّل دون طابور.</p>
      </li>
      <li>
        <div class="lp-visual">
          <div class="lp-press"><span class="lp-wave"></span><span class="lp-wave w2"></span><b>{{ $icon('bell') }} نداء 27</b></div>
        </div>
        <h3><i>3</i> تضغط «نداء»</h3>
        <p>تتغيّر صفحته فورًا، ويظهر رقمه على الشاشة، ويصله تنبيه إن فعّله.</p>
      </li>
    </ol>
  </div>
</section>

<section class="lp-section lp-soft" id="try">
  <div class="lp-wrap">
    <header class="lp-head"><span class="lp-kicker">تجربة تفاعلية</span><h2>أنت الكاشير. جرّب أن تنادي</h2><p>اضغط الزر وراقب ما يراه عميلك. محاكاة داخل الصفحة، ولا يُرسل أي شيء.</p></header>
    <div class="lp-demo" data-state="received">
      <div class="lp-pos">
        <div class="lp-pos-top"><span></span><span></span><span></span><b>لوحة الموظف</b></div>
        <div class="lp-pos-order"><small>طلب رقم</small><strong>27</strong><p>1 × لاتيه · 1 × كرواسون</p></div>
        <ol class="lp-track"><li>مستلم</li><li>قيد التجهيز</li><li>تم النداء</li><li>تم التسليم</li></ol>
        <button type="button" class="lp-btn lp-btn-primary lp-demo-next" disabled>ابدأ التجهيز</button>
        <label class="lp-sound"><input type="checkbox" class="lp-demo-sound" checked> صوت التنبيه</label>
      </div>
      <div class="lp-link-dots" aria-hidden="true"><i></i><i></i><i></i></div>
      <div class="lp-cust" aria-live="polite">
        <div class="lp-phone-head"><b>مقهى المثال</b><small>صفحة العميل</small></div>
        <p class="lp-phone-label">رقم طلبك</p>
        <div class="lp-phone-num">27</div>
        <p class="lp-cust-status">استلمنا طلبك</p>
        <div class="lp-cust-stars" aria-hidden="true">★★★★★</div>
      </div>
    </div>
    <noscript><p class="lp-note">فعّل JavaScript لتشغيل التجربة.</p></noscript>
  </div>
</section>

<section class="lp-section lp-dark" id="screens">
  <div class="lp-wrap">
    <header class="lp-head"><span class="lp-kicker">الشاشات</span><h2>شاشة للصالة، وشاشة للبار</h2><p>تعمل من متصفح التلفاز الذكي أو التابلت. لا أجهزة خاصة.</p></header>
    <div class="lp-screens">
      <figure class="lp-tv">
        <div class="lp-tv-body">
          <div class="lp-tv-main"><h4>تفضّل لاستلام طلبك</h4><div class="lp-nums"><b>27</b><span>24</span><span>23</span></div></div>
          <div class="lp-tv-side"><h4>قيد التجهيز</h4><div class="lp-nums small"><span>28</span><span>29</span><span>30</span><span>31</span></div></div>
        </div>
        <figcaption><b>شاشة النداء</b> أرقام كبيرة تُقرأ من آخر الصالة، مع صوت تنبيه.</figcaption>
      </figure>
      <figure class="lp-tablet">
        <div class="lp-tablet-body">
          <div class="lp-col"><h4>مستلم</h4><article><b>30</b><small>1 × سبانيش لاتيه</small><span>بدء التجهيز</span></article><article><b>31</b><small>2 × فلات وايت</small><span>بدء التجهيز</span></article></div>
          <div class="lp-col"><h4>قيد التجهيز</h4><article><b>28</b><small>1 × V60 · 1 × تشيز كيك</small><span class="ok">جاهز</span></article></div>
        </div>
        <figcaption><b>شاشة التجهيز</b> الطلبات بترتيب وصولها، وتحديثها بلمسة.</figcaption>
      </figure>
    </div>
    <p class="lp-note">اللقطات أمثلة توضيحية.</p>
  </div>
</section>

<section class="lp-section" id="features">
  <div class="lp-wrap">
    <header class="lp-head"><span class="lp-kicker">المزايا</span><h2>كل ما يلزم لتنظيم لحظة الاستلام</h2></header>
    <div class="lp-bento">
      <article class="wide hi"><span class="lp-ico">{{ $icon('bell') }}</span><h3>متابعة مباشرة من الجوال</h3><p>صفحة خفيفة بشعار منشأتك ولونها، تعرض حالة الطلب أولًا بأول، مع إشعار المتصفح لمن يفعّله وتقييم بعد الاستلام.</p></article>
      <article><span class="lp-ico">{{ $icon('screen') }}</span><h3>شاشة نداء</h3><p>أرقام الطلبات الجاهزة فقط، دون أي بيانات للعميل.</p></article>
      <article><span class="lp-ico">{{ $icon('kitchen') }}</span><h3>شاشة تجهيز</h3><p>البار أو المطبخ يرى ما ينتظره ويحدّثه بلمسة.</p></article>
      <article><span class="lp-ico">{{ $icon('plug') }}</span><h3>ربط الكاشير</h3><p>واجهة API، وWebhook موقّع، وموصل Odoo.</p></article>
      <article><span class="lp-ico">{{ $icon('branch') }}</span><h3>فروع وصلاحيات</h3><p>لكل فرع رمزه وشاشته، ولكل موظف صلاحيته.</p></article>
      <article class="wide"><span class="lp-ico">{{ $icon('chart') }}</span><h3>تقارير تكشف الزحام</h3><p>متوسط زمن التجهيز والاستلام، وعدد الطلبات يوميًا، وتقييمات العملاء، مع تصدير CSV.</p></article>
    </div>
  </div>
</section>

<section class="lp-section">
  <div class="lp-wrap lp-split">
    <div>
      <span class="lp-kicker">لوحة الأرقام</span>
      <h2>اعرف ساعة الذروة في مقهاك</h2>
      <p>عدد الطلبات والنداءات، ومتوسط زمن التجهيز والاستلام، وتقييمات العملاء، لكل فرع ولأي فترة، مع تصدير CSV.</p>
    </div>
    <figure class="lp-dash">
      <div class="lp-stats"><div><small>طلبات اليوم</small><b>84</b></div><div><small>متوسط التجهيز</small><b>6.5 <em>د</em></b></div><div><small>التقييم</small><b>4.7 <em>★</em></b></div></div>
      <svg class="lp-bars" viewBox="0 0 320 130" role="img" aria-label="مثال: عدد الطلبات على ساعات اليوم">
        @foreach ([28, 45, 38, 62, 96, 74, 52, 41, 58, 88, 70, 36] as $i => $h)
          <rect x="{{ 8 + $i * 26 }}" y="{{ 112 - $h }}" width="16" height="{{ $h }}" rx="5" @class(['peak' => $h > 80])/>
        @endforeach
        <line x1="0" y1="113" x2="320" y2="113"/>
        <text x="16" y="127">8ص</text><text x="120" y="127">12م</text><text x="224" y="127">4م</text><text x="302" y="127">7م</text>
      </svg>
      <figcaption>أرقام توضيحية</figcaption>
    </figure>
  </div>
</section>

<section class="lp-section lp-soft">
  <div class="lp-wrap lp-split">
    <div class="lp-hub" role="img" aria-label="طرق وصول الطلب إلى حاضر نداء">
      <svg viewBox="0 0 400 300" aria-hidden="true">
        <path d="M70 55 C150 55 140 150 200 150M330 55 C250 55 260 150 200 150M70 245 C150 245 140 150 200 150M330 245 C250 245 260 150 200 150"/>
      </svg>
      <span class="n1"><b>API</b>أي كاشير يدعمه</span>
      <span class="n2"><b>Webhook</b>موقّع وآمن</span>
      <span class="n3"><b>Odoo</b>موصل مباشر</span>
      <span class="n4"><b>يدويًا</b>بضغطة واحدة</span>
      <span class="core"><img src="/assets/icon-192.png" alt="" width="64" height="64">حاضر نداء</span>
    </div>
    <div>
      <span class="lp-kicker">ربط الكاشير</span>
      <h2>الطلب يصل من حيث تبيع</h2>
      <p>اربط نظامك بواجهة API أو Webhook، أو استخدم موصل Odoo. ومن لا يملك كاشيرًا مرتبطًا يضيف الطلب يدويًا في ثوانٍ.</p>
      <p class="lp-small">تكاملات مزودين آخرين تحتاج اعتمادهم، ولا نعلنها قبل تفعيلها.</p>
    </div>
  </div>
</section>

<section class="lp-section">
  <div class="lp-wrap">
    <header class="lp-head"><span class="lp-kicker">المقارنة</span><h2>لماذا تترك أجهزة النداء؟</h2></header>
    <div class="lp-compare">
      <div class="old">
        <h3>أجهزة النداء التقليدية</h3>
        <ul><li>تشتريها مقدّمًا، وعددها يحدّ عدد المنتظرين</li><li>تحتاج شحنًا وصيانة</li><li>قد تضيع أو تتلف</li><li>مداها محدود بمحيط المحل</li></ul>
      </div>
      <div class="new">
        <h3>حاضر نداء</h3>
        <ul><li>{{ $icon('check') }} اشتراك بلا شراء أجهزة</li><li>{{ $icon('check') }} جوال العميل هو الجهاز</li><li>{{ $icon('check') }} تقارير وتقييمات مع كل طلب</li><li>{{ $icon('check') }} يتابع من أي مكان فيه إنترنت</li></ul>
        <small>يلزم العميل جوال متصل بالإنترنت؛ ومن لا يملكه يتابع رقمه على شاشة الصالة.</small>
      </div>
    </div>
  </div>
</section>

<section class="lp-section lp-soft" id="pricing">
  <div class="lp-wrap">
    <header class="lp-head"><span class="lp-kicker">الأسعار</span><h2>باقة تناسب حجمك</h2><p>ابدأ بتجربة مجانية {{ $trialDays }} يومًا، ثم اختر.</p></header>
    @if ($plans->isEmpty())
      <div class="lp-soon"><h3>تُعلن الأسعار قريبًا</h3><p>ابدأ الآن بتجربة مجانية {{ $trialDays }} يومًا.</p><a class="lp-btn lp-btn-primary" href="{{ route('register') }}">ابدأ مجانًا</a></div>
    @else
      <div class="lp-pricing">
        <input class="lp-radio" type="radio" name="bill" id="bill-m" checked>
        <input class="lp-radio" type="radio" name="bill" id="bill-y">
        <div class="lp-switch"><label for="bill-m">شهري</label><label for="bill-y">سنوي <em>أوفر</em></label></div>
        <div class="lp-plans">
          @foreach ($plans as $p)
            @php($saving = $p->price_monthly * 12 - $p->price_yearly)
            <article @class(['lp-plan', 'best' => $p->code === 'pro'])>
              @if ($p->code === 'pro')<span class="lp-badge">تشمل ربط الكاشير</span>@endif
              <h3>{{ $p->name }}</h3><p class="lp-desc">{{ $p->description }}</p>
              <div class="lp-price m"><b>{{ $price($p->price_monthly) }}</b><span>ر.س / شهر</span></div>
              <div class="lp-price y"><b>{{ $price($p->price_yearly) }}</b><span>ر.س / سنة</span></div>
              <p class="lp-save m">أو {{ $price($p->price_yearly) }} ر.س سنويًا</p>
              <p class="lp-save y">@if ($saving > 0)توفّر {{ $price($saving) }} ر.س في السنة@endif</p>
              <a class="lp-btn {{ $p->code === 'pro' ? 'lp-btn-primary' : 'lp-btn-line' }}" href="{{ route('register') }}">ابدأ مجانًا</a>
              <ul>
                <li>{{ $icon('check') }} {{ $count($p->max_branches, 'فرع واحد', 'فرعان', 'فروع', 'فرعًا') }}</li>
                <li>{{ $icon('check') }} حتى {{ $count($p->max_staff, 'مستخدم واحد', 'مستخدمين', 'مستخدمين', 'مستخدمًا') }}</li>
                <li>{{ $icon('check') }} {{ $p->max_orders_month ? $p->max_orders_month.' طلب شهريًا' : 'طلبات بلا حد' }}</li>
                <li>{{ $icon('check') }} {{ $p->sms_month ? $p->sms_month.' رسالة SMS شهريًا' : 'الرسائل النصية بحزم إضافية' }}</li>
                <li>{{ $icon('check') }} {{ ($p->features['pos'] ?? false) ? 'ربط أنظمة الكاشير' : 'إدخال يدوي للطلبات' }}</li>
              </ul>
            </article>
          @endforeach
        </div>
      </div>
      @if ($vat)<p class="lp-note">{{ $vat }}</p>@endif
    @endif
  </div>
</section>

<section class="lp-section">
  <div class="lp-wrap lp-faq">
    <header class="lp-head"><span class="lp-kicker">أسئلة شائعة</span><h2>قبل أن تبدأ</h2></header>
    <div>
      <details open><summary>هل يحتاج العميل إلى تطبيق؟</summary><p>لا. يعمل من متصفح الجوال.</p></details>
      <details><summary>هل تصل الإشعارات لكل الأجهزة؟</summary><p>يلزم أن يفعّلها العميل. على iPhone يلزم أيضًا إضافة الصفحة إلى الشاشة الرئيسية (iOS 16.4 فأحدث). وإلا فالصفحة المفتوحة وشاشة النداء تعرضان الحالة.</p></details>
      <details><summary>ماذا بعد انتهاء التجربة؟</summary><p>تتوقف الخدمات المدفوعة حتى تشترك، ولا تُحذف بياناتك ولا يُخصم أي مبلغ.</p></details>
      <details><summary>أي أنظمة كاشير تدعمون؟</summary><p>أي نظام يستطيع استدعاء API أو إرسال Webhook، وOdoo. تكاملات أخرى تُفعَّل بعد اعتماد مزوديها.</p></details>
    </div>
  </div>
</section>

<section class="lp-final">
  <div class="lp-wrap">
    <h2>جرّبه في مقهاك هذا الأسبوع</h2>
    <p>سجّل منشأتك، اطبع رمز QR، ونادِ أول عميل.</p>
    <a class="lp-btn lp-btn-white lp-btn-lg" href="{{ route('register') }}">ابدأ مجانًا {{ $trialDays }} يومًا</a>
  </div>
</section>
</main>

<footer class="lp-footer">
  <div class="lp-wrap lp-nav-row">
    <span>حاضر نداء © {{ date('Y') }} — من منظومة حاضر</span>
    <span class="lp-actions"><a href="{{ route('terms') }}">الشروط</a><a href="{{ route('privacy') }}">الخصوصية</a></span>
  </div>
</footer>
<script src="/assets/landing.js" defer></script>
@endsection
