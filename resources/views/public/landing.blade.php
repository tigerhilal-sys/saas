@extends('layouts.public')
@section('title', 'نداء العملاء ومتابعة الطلبات للمطاعم والكافيهات')
@section('content')
<section class="hero"><div class="wrap">
  <h1>عميلك يعرف أن طلبه جاهز<br>دون أجهزة نداء ولا ازدحام</h1>
  <p>حاضر نداء يحوّل جوال العميل إلى جهاز النداء: يمسح الرمز، يتابع طلبه مباشرة، ويصله التنبيه لحظة الجاهزية.</p>
  <div class="row sp"><a class="btn blue lg" href="{{ route('register') }}">ابدأ مجانًا {{ $trialDays }} يومًا</a><a class="btn ghost lg" href="#how">كيف يعمل؟</a></div>
  <p class="small">بلا بطاقة دفع، وبلا خصم تلقائي.</p>
</div></section>
<section class="section"><div class="wrap">
  <h2>المزايا</h2>
  <div class="grid">
    @foreach ([
      ['متابعة مباشرة', 'صفحة خفيفة لحالة الطلب بلا تحميل تطبيق، مع إشعار المتصفح لمن يفعّله.'],
      ['شاشة نداء', 'اعرض الأرقام الجاهزة على أي تلفاز أو تابلت في الصالة.'],
      ['شاشة تجهيز', 'المطبخ يرى الطلبات بترتيب وصولها ويحدّثها بلمسة.'],
      ['ربط الكاشير', 'واجهة API وWebhook موقّع وموصل Odoo، ليصل الطلب دون إدخال يدوي.'],
      ['فروع وصلاحيات', 'لكل فرع رمزه وشاشته، ولكل موظف صلاحيته.'],
      ['تقارير وتقييمات', 'أزمنة التجهيز والاستلام وتقييم العملاء.'],
    ] as [$title, $text])
      <div class="card"><h3>{{ $title }}</h3><p class="muted">{{ $text }}</p></div>
    @endforeach
  </div>
</div></section>
<section class="section" id="how"><div class="wrap">
  <h2>آلية العمل</h2>
  <div class="grid">
    @foreach (['يُنشأ الطلب من الكاشير أو يدويًا بضغطة.', 'يمسح العميل رمز QR ويغادر الطابور.', 'يضغط الموظف «نداء» عند الجاهزية.', 'يصل العميلَ التنبيه ويظهر رقمه على الشاشة.'] as $i => $step)
      <div class="card"><b class="price">{{ $i + 1 }}</b><p>{{ $step }}</p></div>
    @endforeach
  </div>
</div></section>
<section class="section" id="pricing"><div class="wrap">
  <h2>الباقات</h2>
  @if ($plans->isEmpty())
    <div class="empty">تُعلن الأسعار قريبًا. ابدأ الآن بتجربة مجانية {{ $trialDays }} يومًا.</div>
  @else
    <div class="grid">
      @foreach ($plans as $p)
        <div class="card">
          <h3>{{ $p->name }}</h3><p class="muted small">{{ $p->description }}</p>
          <div class="price">{{ money($p->price_monthly) }}<span class="small muted"> شهريًا</span></div>
          <p class="small muted">أو {{ money($p->price_yearly) }} سنويًا</p>
          <ul><li>{{ $p->max_branches }} فرع</li><li>حتى {{ $p->max_staff }} مستخدم</li>
            <li>{{ $p->max_orders_month ? $p->max_orders_month.' طلب شهريًا' : 'طلبات بلا حد' }}</li>
            <li>{{ $p->sms_month ? $p->sms_month.' رسالة SMS شهريًا' : 'الرسائل النصية بحزم إضافية' }}</li>
            <li>{{ ($p->features['pos'] ?? false) ? 'ربط أنظمة الكاشير' : 'إدخال يدوي للطلبات' }}</li></ul>
          <a class="btn block" href="{{ route('register') }}">ابدأ مجانًا</a>
        </div>
      @endforeach
    </div>
    @if ($vat)<p class="small muted">{{ $vat }}</p>@endif
  @endif
</div></section>
<section class="section"><div class="wrap">
  <h2>الأسئلة الشائعة</h2>
  <details><summary>هل يحتاج العميل إلى تطبيق؟</summary><p>لا. يعمل من متصفح الجوال.</p></details>
  <details><summary>هل تصل الإشعارات لكل الأجهزة؟</summary><p>يلزم أن يفعّلها العميل. على iPhone يلزم أيضًا إضافة الصفحة إلى الشاشة الرئيسية (iOS 16.4 فأحدث). وإلا فالصفحة المفتوحة وشاشة النداء تعرضان الحالة.</p></details>
  <details><summary>ماذا بعد انتهاء التجربة؟</summary><p>تتوقف الخدمات المدفوعة حتى تشترك، ولا تُحذف بياناتك ولا يُخصم أي مبلغ.</p></details>
  <details><summary>أي أنظمة كاشير تدعمون؟</summary><p>أي نظام يستطيع استدعاء API أو إرسال Webhook، وOdoo. تكاملات أخرى تُفعَّل بعد اعتماد مزوديها.</p></details>
</div></section>
@endsection
