@extends('layouts.admin')
@section('title', 'المدفوعات')
@section('content')
<h1>المدفوعات</h1>
<div class="row">@foreach (['' => 'الكل', 'paid' => 'ناجحة', 'failed' => 'فاشلة', 'pending' => 'معلقة', 'review' => 'مراجعة'] as $k => $v)<a class="btn ghost sm" href="{{ route('admin.payments', $k ? ['status' => $k] : []) }}">{{ $v }}</a>@endforeach</div>
@if ($payments->isEmpty())<div class="empty sp">لا مدفوعات.</div>@else<div class="card table sp"><table><tr><th>التاريخ</th><th>المنشأة</th><th>المرجع</th><th>مرجع البوابة</th><th>البوابة</th><th>الغرض</th><th>الإجمالي</th><th>الحالة</th></tr>
@foreach ($payments as $p)<tr><td>{{ dt($p->created_at) }}</td><td><a href="{{ route('admin.tenant', $p->tenant_id) }}">{{ $p->name }}</a></td><td class="ltr">{{ $p->reference }}</td><td class="ltr small">{{ $p->gateway_payment_id }}</td><td>{{ $p->gateway }} <span class="small muted">{{ $p->mode }}</span></td><td>{{ $p->purpose }}</td><td>{{ money($p->total) }}</td><td><span class="badge {{ $p->status }}">{{ $p->status }}</span><div class="small muted">{{ $p->failure_reason }}</div></td></tr>@endforeach</table></div>{{ $payments->links('components.pager') }}@endif
@endsection
