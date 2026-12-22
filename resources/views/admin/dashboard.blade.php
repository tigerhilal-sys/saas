@extends('layouts.admin')
@section('title', 'لوحة المالك')
@section('content')
<h1>الرئيسية</h1>
@unless ($published)<div class="alert warn">الأسعار <b>غير منشورة</b>. راجع دراسة السوق ثم الباقات، وفعّل «نشر الأسعار» من <a href="{{ route('admin.settings') }}">الإعدادات</a>.</div>@endunless
@if ($review)<div class="alert error">{{ $review }} عملية دفع تحتاج <a href="{{ route('admin.payments', ['status' => 'review']) }}">مراجعة</a>.</div>@endif
<div class="grid">
  @foreach (['active'=>'اشتراكات فعالة','trial'=>'في التجربة','grace'=>'فترة سماح','expired'=>'منتهية','suspended'=>'موقوفة','pending'=>'بانتظار التحقق'] as $k => $label)
    <a class="card stat" href="{{ route('admin.tenants', ['state' => $k]) }}"><span>{{ $label }}</span><b>{{ $states[$k] ?? 0 }}</b></a>
  @endforeach
  <div class="card stat"><span>إجمالي المحصّل</span><b>{{ money($revenueTotal) }}</b></div>
  <div class="card stat"><span>محصّل هذا الشهر</span><b>{{ money($revenueMonth) }}</b></div>
  <div class="card stat"><span>الإيراد الشهري المتكرر (MRR)</span><b>{{ money($mrr) }}</b></div>
</div>
<div class="card sp"><h2>الاستخدام المجمّع (30 يومًا)</h2><p>{{ number_format($usage->orders_30d) }} طلب · {{ number_format($usage->calls_30d) }} نداء على مستوى المنصة كلها.</p>
<p class="small muted">لا تتيح هذه اللوحة تفاصيل طلبات أي منشأة أو عملائها؛ دور قاعدة البيانات الخاص بها لا يملك صلاحية قراءتها.</p></div>
@endsection
