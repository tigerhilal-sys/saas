@extends('layouts.admin')
@section('title', 'المنشآت')
@section('content')
<div class="row between"><h1>المنشآت <span class="badge">{{ $tenants->total() }}</span></h1><a class="btn ghost" href="{{ route('admin.tenants.csv', request()->query()) }}">تصدير CSV</a></div>
<form class="card row" method="get">
  <input name="q" value="{{ request('q') }}" placeholder="اسم، بريد، جوال" aria-label="بحث">
  <select name="state" aria-label="الحالة"><option value="">كل الحالات</option>@foreach (STATE_AR as $k => $v)<option value="{{ $k }}" @selected(request('state') === $k)>{{ $v }}</option>@endforeach</select>
  <select name="plan" aria-label="الباقة"><option value="">كل الباقات</option>@foreach ($plans as $p)<option value="{{ $p->id }}" @selected((int) request('plan') === $p->id)>{{ $p->name }}</option>@endforeach</select>
  <label>من<input type="date" name="from" value="{{ request('from') }}"></label><label>إلى<input type="date" name="to" value="{{ request('to') }}"></label>
  <button class="btn">تصفية</button>
</form>
@if ($tenants->isEmpty())<div class="empty sp">لا منشآت مطابقة.</div>@else
<div class="card table sp"><table>
<tr><th>المنشأة</th><th>المسؤول</th><th>التواصل</th><th>التسجيل</th><th>الحالة</th><th>الباقة والمدة</th><th>التجربة</th><th>الفروع</th><th>POS</th><th>آخر دفعة</th></tr>
@foreach ($tenants as $t)<tr>
  <td><a href="{{ route('admin.tenant', $t->id) }}">{{ $t->name }}</a><br><span class="small muted">{{ $t->trade_name }}</span></td>
  <td>{{ $t->owner_name }}</td><td class="ltr small">{{ $t->contact_email }}<br>{{ $t->contact_phone }}</td><td>{{ dt($t->created_at, 'Y-m-d') }}</td>
  <td><span class="badge {{ $t->state }}">{{ STATE_AR[$t->state] }}</span></td>
  <td>{{ $t->plan_name ?? '—' }}@if ($t->ends_at)<br><span class="small muted">{{ dt($t->starts_at, 'Y-m-d') }} ← {{ dt($t->ends_at, 'Y-m-d') }}</span>@endif</td>
  <td class="small">{{ $t->trial_ends_at ? dt($t->trial_ends_at, 'Y-m-d') : 'بلا تجربة' }}</td><td>{{ $t->branches }}</td><td class="small ltr">{{ $t->pos ?? '—' }}</td>
  <td class="small">@if ($t->last_payment_ref)<span class="badge {{ $t->last_payment_status }}">{{ $t->last_payment_status }}</span><br><span class="ltr">{{ $t->last_payment_ref }}</span>@else — @endif</td>
</tr>@endforeach
</table></div>{{ $tenants->links('components.pager') }}@endif
@endsection
