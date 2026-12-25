@extends('layouts.base')
@section('root')
<div class="shell">
  <aside class="side">
    <div class="row between"><div class="logo"><img src="/assets/icon-192.png" alt="">حاضر نداء</div><button class="btn ghost sm menu-btn" data-menu type="button">☰ القائمة</button></div>
    <div class="small">{{ $tenant->trade_name }}</div>
    <nav>
      @php
        $links = [
          ['app.dashboard', 'الرئيسية', ['owner','manager']], ['app.orders', 'الطلبات', ['owner','manager','cashier']],
          ['app.screens', 'شاشة النداء', ['owner','manager','cashier']], ['app.kitchen', 'شاشة التجهيز', ['owner','manager','cashier','kitchen']],
          ['app.branches', 'الفروع', ['owner','manager']], ['app.staff', 'الموظفون', ['owner','manager']],
          ['app.pos', 'أنظمة الكاشير', ['owner','manager']], ['app.qr', 'QR', ['owner','manager']],
          ['app.identity', 'إعدادات الهوية', ['owner']], ['app.experience', 'تجربة العميل', ['owner']], ['app.reports', 'التقارير', ['owner','manager']],
          ['app.ratings', 'التقييمات', ['owner','manager']], ['app.billing', 'الاشتراك والفواتير', ['owner']],
          ['app.account', 'إعدادات الحساب', ['owner','manager','cashier','kitchen']],
        ];
      @endphp
      @foreach ($links as [$route, $label, $roles])
        @if ($me->hasRole(...$roles))<a href="{{ route($route) }}" @class(['on' => request()->routeIs($route)])>{{ $label }}</a>@endif
      @endforeach
      <form method="post" action="{{ route('logout') }}">@csrf<button class="btn ghost sm block sp">تسجيل الخروج</button></form>
    </nav>
  </aside>
  <main class="main">
    @if ($accessState === 'trial')<div class="alert warn noprint">تجربة مجانية: بقي <b>{{ $daysLeft }}</b> يوم. @if ($me->role === 'owner')<a href="{{ route('app.billing') }}">اختر باقتك</a>@endif</div>
    @elseif ($accessState === 'grace')<div class="alert error noprint">انتهى اشتراكك. بقي {{ $daysLeft }} يوم من فترة السماح.</div>
    @elseif ($accessState === 'expired')<div class="alert error noprint">انتهت الفترة. الخدمات المدفوعة متوقفة وبياناتك محفوظة.</div>
    @elseif ($accessState === 'active' && $daysLeft <= 7)<div class="alert warn noprint">ينتهي اشتراكك خلال {{ $daysLeft }} يوم.</div>@endif
    <x-flash/>
    @yield('content')
  </main>
</div>
@endsection
@push('scripts')<script src="/assets/app.js" defer></script>@endpush
