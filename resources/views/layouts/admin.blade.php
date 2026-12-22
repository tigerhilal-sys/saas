@extends('layouts.base')
@section('root')
<div class="shell">
  <aside class="side">
    <div class="row between"><div class="logo"><img src="/assets/icon-192.png" alt="">مالك المنصة</div><button class="btn ghost sm menu-btn" data-menu type="button">☰ القائمة</button></div>
    <nav>
      @foreach (['dashboard'=>'الرئيسية','tenants'=>'المنشآت','subscriptions'=>'الاشتراكات','plans'=>'الباقات والأسعار','payments'=>'المدفوعات','invoices'=>'الفواتير','gateways'=>'بوابات الدفع','pos'=>'تكاملات POS','revenue'=>'تقارير الإيرادات','settings'=>'إعدادات المنصة','audit'=>'سجل التدقيق'] as $r => $label)
        <a href="{{ route('admin.'.$r) }}" @class(['on' => request()->routeIs('admin.'.$r)])>{{ $label }}</a>
      @endforeach
      <form method="post" action="{{ route('admin.logout') }}">@csrf<button class="btn ghost sm block sp">خروج</button></form>
    </nav>
  </aside>
  <main class="main"><x-flash/>@yield('content')</main>
</div>
@endsection
@push('scripts')<script src="/assets/app.js" defer></script>@endpush
