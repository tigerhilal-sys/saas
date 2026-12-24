@extends('layouts.app')
@section('title', 'الاشتراك والفواتير')
@section('content')
<h1>الاشتراك والفواتير</h1>
<div class="card">
  <div class="row between"><h2>الحالة: <span class="badge {{ $accessState }}">{{ STATE_AR[$accessState] }}</span></h2><span>المتبقي: <b>{{ $daysLeft }}</b> يوم</span></div>
  @if ($sub)
    <p>باقة {{ $plan->name }} ({{ \App\Services\Billing::PERIODS[$sub->period] }}) حتى <b>{{ dt($sub->ends_at, 'Y-m-d') }}</b>. {{ $sub->auto_renew ? 'التجديد التلقائي مفعّل.' : 'لا تجديد تلقائي.' }}</p>
    @if ($nextPlan)<div class="alert warn">عند التجديد القادم: {{ $nextPlan->name }} ({{ \App\Services\Billing::PERIODS[$sub->next_period] }}).</div>@endif
    @if ($sub->cancel_at_period_end)
      <div class="alert warn">ملغى: يتوقف في {{ dt($sub->ends_at, 'Y-m-d') }}.</div><form method="post" action="{{ route('app.billing.resume') }}">@csrf<button class="btn sm">التراجع عن الإلغاء</button></form>
    @elseif ($sub->ends_at->isFuture())
      <form method="post" action="{{ route('app.billing.cancel') }}" data-confirm="إلغاء الاشتراك عند نهاية المدة؟">@csrf<button class="btn bad sm">إلغاء الاشتراك</button></form>
    @endif
  @endif
</div>
@if ($plans->isEmpty())
  <div class="empty sp">لم تُنشر الأسعار بعد. سنبلغك قبل انتهاء التجربة.</div>
@else
  <form class="row sp" method="get"><input name="coupon" value="{{ $coupon }}" placeholder="كوبون خصم" aria-label="كوبون خصم"><button class="btn ghost">تطبيق</button></form>
  @if ($couponError)<div class="alert error">{{ $couponError }}</div>@endif
  @unless ($gateway)<div class="alert warn">الدفع الإلكتروني غير مفعّل حاليًا.</div>@endunless
  <div class="grid sp">@foreach ($plans as $p)
    <div class="card"><h3>{{ $p->name }}</h3>
      <p class="small muted">{{ $p->max_branches }} فرع · {{ $p->max_staff }} مستخدم · {{ $p->sms_month }} SMS</p>
      @foreach (\App\Services\Billing::PERIODS as $period => $label)
        @php($q = $quotes[$p->id][$period])
        <form class="sp" method="post" action="{{ route('app.billing.checkout') }}">@csrf
          <input type="hidden" name="plan" value="{{ $p->id }}"><input type="hidden" name="period" value="{{ $period }}"><input type="hidden" name="coupon" value="{{ $couponError ? '' : $coupon }}">
          <div><b>{{ money($q['list_price']) }}</b> <span class="muted">{{ $label }}</span></div>
          <div class="small muted">@if ($q['discount'])خصم {{ money($q['discount']) }} · @endif @if ($q['credit'])رصيد متبقٍ {{ money($q['credit']) }} · @endif @if ($q['vat'])ضريبة {{ money($q['vat']) }} · @endif المستحق {{ money($q['total']) }}@if ($q['unused_credit']) · <b>رصيدك أكبر من هذه المدة، اختر السنوي</b>@endif</div>
          @if ($canAutoRenew && $q['purpose'] !== 'downgrade')<label class="check small"><input type="checkbox" name="auto_renew" value="1"> أوافق على حفظ البطاقة وتجديد الاشتراك تلقائيًا (يمكن الإلغاء)</label>@endif
          <button class="btn block {{ $q['purpose'] === 'downgrade' ? 'ghost' : 'blue' }}">{{ ['new'=>'اشترك','renew'=>'جدّد','upgrade'=>'ترقية','downgrade'=>'تخفيض عند التجديد'][$q['purpose']] }} — {{ $label }}</button>
        </form>
      @endforeach
    </div>@endforeach
  </div>
  @if (\App\Services\Sms::configured())
  <form class="card row between sp" method="post" action="{{ route('app.billing.sms') }}">@csrf<span>حزمة {{ $smsPack }} رسالة SMS — {{ money($smsPrice) }} · رصيدك الإضافي: {{ $tenant->sms_credits }}</span><button class="btn ghost">شراء</button></form>
  @endif
@endif
<div class="card table sp"><h2>الفواتير</h2>
  @if ($invoices->isEmpty())<p class="muted">لا فواتير بعد.</p>@else<table><tr><th>الرقم</th><th>التاريخ</th><th>الإجمالي</th><th></th></tr>@foreach ($invoices as $i)<tr><td class="ltr">{{ $i->number }}</td><td>{{ dt($i->issued_at, 'Y-m-d') }}</td><td>{{ money($i->total) }}</td><td><a href="{{ route('app.billing.invoice', $i->id) }}">عرض</a></td></tr>@endforeach</table>@endif
</div>
<div class="card table sp"><h2>سجل المدفوعات</h2><table>@forelse ($payments as $p)<tr><td>{{ dt($p->created_at) }}</td><td class="ltr">{{ $p->reference }}</td><td>{{ money($p->total) }}</td><td><span class="badge {{ $p->status }}">{{ $p->status }}</span></td><td class="small">{{ $p->failure_reason }}</td></tr>@empty<tr><td class="muted">لا عمليات.</td></tr>@endforelse</table></div>
@endsection
