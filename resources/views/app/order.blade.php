@extends('layouts.app')
@section('title', 'طلب '.$order->number)
@section('content')
<div class="row between noprint"><h1>طلب {{ $order->number }} <span class="badge {{ $order->status }}">{{ STATUS_AR[$order->status] }}</span></h1><a class="btn ghost" href="{{ route('app.orders', ['branch' => $order->branch_id]) }}">عودة للطلبات</a></div>
<div class="grid2">
  <div class="card center">
    <p>اطلب من العميل مسح الرمز ليتابع طلبه</p>
    <img class="qr" alt="رمز متابعة الطلب" src="{{ \App\Http\Controllers\Tenant\ManageController::qrSvg($order->trackingUrl()) }}">
    <p class="small ltr"><a href="{{ $order->trackingUrl() }}" target="_blank">{{ $order->trackingUrl() }}</a></p>
    <button class="btn ghost sm noprint" data-print type="button">طباعة</button>
  </div>
  <div class="card noprint"><h2>السجل</h2>
    <table>@foreach ($events as $e)<tr><td>{{ ['received'=>'استلام','preparing'=>'بدء التجهيز','ready'=>'جاهز','called'=>'نداء','recalled'=>'إعادة نداء','delivered'=>'تسليم','cancelled'=>'إلغاء','qr_claimed'=>'ربط جوال العميل'][$e->type] ?? $e->type }}</td><td>{{ dt($e->created_at, 'H:i:s') }}</td></tr>@endforeach</table>
    @if ($notes->count())<h3 class="sp">التنبيهات</h3><table>@foreach ($notes as $n)<tr><td>{{ strtoupper($n->channel) }}</td><td><span class="badge {{ $n->status }}">{{ $n->status }}</span></td><td class="small">{{ $n->detail }}</td><td>{{ dt($n->created_at, 'H:i:s') }}</td></tr>@endforeach</table>@endif
    @if (! in_array($order->status, ['delivered','cancelled']))
      <form class="sp" method="post" action="{{ route('app.orders.status', $order->id) }}" data-confirm="إلغاء الطلب؟">@csrf<input type="hidden" name="status" value="cancelled"><button class="btn bad sm">إلغاء الطلب</button></form>
    @endif
  </div>
</div>
@endsection
