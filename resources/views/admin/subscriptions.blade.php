@extends('layouts.admin')
@section('title', 'الاشتراكات')
@section('content')
<div class="row between"><h1>الاشتراكات</h1><a class="btn ghost" href="{{ route('admin.subscriptions.csv', request()->query()) }}">تصدير CSV</a></div>
<div class="row"><a class="btn ghost sm" href="{{ route('admin.subscriptions') }}">الكل</a><a class="btn ghost sm" href="{{ route('admin.subscriptions', ['show' => 'ending']) }}">تنتهي خلال 14 يومًا</a><a class="btn ghost sm" href="{{ route('admin.subscriptions', ['show' => 'ended']) }}">منتهية</a></div>
@if ($subs->isEmpty())<div class="empty sp">لا اشتراكات.</div>@else<div class="card table sp"><table><tr><th>المنشأة</th><th>الباقة</th><th>الدورة</th><th>من</th><th>إلى</th><th>ملاحظات</th></tr>
@foreach ($subs as $s)<tr><td><a href="{{ route('admin.tenant', $s->tenant_id) }}">{{ $s->name }}</a></td><td>{{ $s->plan_name }}</td><td>{{ \App\Services\Billing::PERIODS[$s->period] }}</td><td>{{ dt($s->starts_at, 'Y-m-d') }}</td><td>{{ dt($s->ends_at, 'Y-m-d') }}</td><td class="small">{{ $s->cancel_at_period_end ? 'ملغى التجديد' : '' }} {{ $s->auto_renew ? 'تجديد تلقائي' : '' }}</td></tr>@endforeach</table></div>{{ $subs->links('components.pager') }}@endif
@endsection
