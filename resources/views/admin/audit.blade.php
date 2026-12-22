@extends('layouts.admin')
@section('title', 'سجل التدقيق')
@section('content')
<h1>سجل التدقيق الأمني</h1>
<form class="row" method="get"><input name="action" value="{{ request('action') }}" placeholder="مثل admin. أو login." class="ltr" aria-label="الإجراء"><button class="btn">تصفية</button></form>
<div class="card table sp"><table><tr><th>الوقت</th><th>الفاعل</th><th>الإجراء</th><th>المنشأة</th><th>IP</th><th>تفاصيل</th></tr>@forelse ($logs as $l)<tr><td>{{ dt($l->created_at, 'Y-m-d H:i:s') }}</td><td>{{ $l->actor_type }} {{ $l->actor_id }}</td><td class="ltr">{{ $l->action }}</td><td class="ltr small">{{ $l->tenant_id ? substr($l->tenant_id, 0, 8) : '—' }}</td><td class="ltr small">{{ $l->ip }}</td><td class="ltr small">{{ $l->meta }}</td></tr>@empty<tr><td colspan="6" class="muted">لا سجلات.</td></tr>@endforelse</table></div>
{{ $logs->links('components.pager') }}
@endsection
