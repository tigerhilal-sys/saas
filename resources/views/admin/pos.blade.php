@extends('layouts.admin')
@section('title', 'تكاملات POS')
@section('content')
<h1>تكاملات POS وحالتها</h1>
<div class="card table"><table><tr><th>المزود</th><th>الحالة</th><th>العدد</th></tr>@forelse ($summary as $s)<tr><td>{{ $s->provider }}</td><td><span class="badge {{ $s->status }}">{{ $s->status }}</span></td><td>{{ $s->n }}</td></tr>@empty<tr><td colspan="3" class="muted">لا اتصالات بعد.</td></tr>@endforelse</table></div>
<div class="card table sp"><h2>اتصالات متعثرة</h2><table>@forelse ($broken as $b)<tr><td><a href="{{ route('admin.tenant', $b->tenant_id) }}">{{ $b->name }}</a></td><td>{{ $b->provider }}</td><td><span class="badge {{ $b->status }}">{{ $b->status }}</span></td><td class="small">آخر نجاح {{ dt($b->last_success_at) }} · آخر خطأ {{ dt($b->last_error_at) }}</td></tr>@empty<tr><td class="muted">لا يوجد.</td></tr>@endforelse</table></div>
@endsection
