@extends('layouts.app')
@section('title', 'التقارير')
@section('content')
<h1>التقارير</h1>
<form class="card row" method="get">
  <label>من<input type="date" name="from" value="{{ $from }}"></label><label>إلى<input type="date" name="to" value="{{ $to }}"></label>
  <label>الفرع<select name="branch">@if ($me->role === 'owner')<option value="">الكل</option>@endif @foreach ($branches as $b)<option value="{{ $b->id }}" @selected((int) request('branch') === $b->id)>{{ $b->name }}</option>@endforeach</select></label>
  <button class="btn">عرض</button><a class="btn ghost" href="{{ route('app.reports.csv', request()->query()) }}">تصدير CSV</a>
</form>
<div class="grid sp">
  @foreach (['الطلبات' => $s->total, 'من الكاشير/API' => $s->from_pos, 'الملغاة' => $s->cancelled, 'النداءات' => $s->calls, 'متوسط التجهيز' => $s->prep ? round($s->prep/60,1).' د' : '—', 'متوسط الاستلام' => $s->pickup ? round($s->pickup/60,1).' د' : '—'] as $k => $v)
    <div class="card stat"><span>{{ $k }}</span><b>{{ $v }}</b></div>@endforeach
</div>
<div class="grid2 sp">
  <div class="card table"><h2>يوميًا</h2>@if ($days->isEmpty())<div class="empty">لا طلبات في الفترة.</div>@else<table>@foreach ($days as $d)<tr><td>{{ $d->business_date }}</td><td>{{ $d->n }}</td><td><progress max="{{ $days->max('n') }}" value="{{ $d->n }}"></progress></td></tr>@endforeach</table>@endif</div>
  <div class="card table"><h2>التنبيهات</h2><table>@forelse ($notifications as $n)<tr><td>{{ strtoupper($n->channel) }}</td><td><span class="badge {{ $n->status }}">{{ $n->status }}</span></td><td>{{ $n->n }}</td></tr>@empty<tr><td class="muted">لا يوجد</td></tr>@endforelse</table></div>
</div>
@endsection
