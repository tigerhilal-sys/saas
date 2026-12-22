@extends('layouts.admin')
@section('title', $t->name)
@section('content')
<h1>{{ $t->name }} <span class="badge {{ $t->state }}">{{ STATE_AR[$t->state] }}</span></h1>
<div class="grid2">
  <div class="card"><h2>بيانات المنشأة</h2><table>
    @foreach (['الاسم التجاري' => $t->trade_name, 'النشاط' => ACTIVITY_AR[$t->activity_type] ?? $t->activity_type, 'المسؤول' => $t->owner_name, 'البريد' => $t->contact_email, 'الجوال' => $t->contact_phone, 'التسجيل' => dt($t->created_at), 'الفروع' => $t->branches, 'نهاية التجربة' => $t->trial_ends_at ? dt($t->trial_ends_at) : 'بلا تجربة', 'الباقة' => $t->plan_name ?? '—', 'الاشتراك' => $t->ends_at ? dt($t->starts_at, 'Y-m-d').' ← '.dt($t->ends_at, 'Y-m-d') : '—'] as $k => $v)
      <tr><th>{{ $k }}</th><td>{{ $v }}</td></tr>@endforeach</table></div>
  <div class="card"><h2>إدارة الاشتراك</h2>
    @if ($t->state !== 'pending')
    <form method="post" action="{{ route('admin.tenant', $t->id) }}">@csrf
      <div class="field"><label>الإجراء<select name="action"><option value="extend_trial">تمديد التجربة</option><option value="suspend">إيقاف المنشأة</option><option value="activate">إعادة التفعيل</option></select></label></div>
      <x-field name="days" label="أيام التمديد" type="number" value="7" min="1" max="90" /><x-field name="reason" label="السبب (يُسجل)" required />
      <button class="btn">تنفيذ</button></form>
    @endif
    <h3 class="sp">اتصالات POS</h3><table>@forelse ($pos as $p)<tr><td>{{ $p->provider }}</td><td><span class="badge {{ $p->status }}">{{ $p->status }}</span></td><td class="small">{{ dt($p->last_success_at) }}</td></tr>@empty<tr><td class="muted">لا يوجد</td></tr>@endforelse</table></div>
</div>
<div class="card table sp"><h2>المدفوعات</h2><table>@forelse ($payments as $p)<tr><td>{{ dt($p->created_at) }}</td><td class="ltr">{{ $p->reference }}</td><td>{{ $p->gateway }} ({{ $p->mode }})</td><td>{{ money($p->total) }}</td><td><span class="badge {{ $p->status }}">{{ $p->status }}</span></td></tr>@empty<tr><td class="muted">لا يوجد</td></tr>@endforelse</table></div>
<div class="card table sp"><h2>الفواتير</h2><table>@forelse ($invoices as $i)<tr><td class="ltr"><a href="{{ route('admin.invoice', $i->id) }}">{{ $i->number }}</a></td><td>{{ dt($i->issued_at, 'Y-m-d') }}</td><td>{{ money($i->total) }}</td></tr>@empty<tr><td class="muted">لا يوجد</td></tr>@endforelse</table></div>
<div class="card table sp"><h2>سجل الاشتراك</h2><table>@forelse ($events as $e)<tr><td>{{ dt($e->created_at) }}</td><td class="ltr">{{ $e->type }}</td><td class="small ltr">{{ $e->meta }}</td></tr>@empty<tr><td class="muted">لا يوجد</td></tr>@endforelse</table></div>
@endsection
