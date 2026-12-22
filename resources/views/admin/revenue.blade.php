@extends('layouts.admin')
@section('title', 'تقارير الإيرادات')
@section('content')
<h1>تقارير الإيرادات</h1>
<div class="card table"><table><tr><th>الشهر</th><th>العمليات</th><th>الصافي</th><th>الضريبة</th><th>الإجمالي</th></tr>@forelse ($months as $m)<tr><td class="ltr">{{ $m->month }}</td><td>{{ $m->n }}</td><td>{{ money($m->net) }}</td><td>{{ money($m->vat) }}</td><td>{{ money($m->total) }}</td></tr>@empty<tr><td colspan="5" class="muted">لا إيرادات بعد.</td></tr>@endforelse</table></div>
<div class="card table sp"><h2>حسب الباقة</h2><table>@forelse ($byPlan as $p)<tr><td>{{ $p->plan }}</td><td>{{ $p->n }}</td><td>{{ money($p->total) }}</td></tr>@empty<tr><td class="muted">لا يوجد.</td></tr>@endforelse</table></div>
@endsection
