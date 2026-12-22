@extends('layouts.app')
@section('title', 'الرئيسية')
@section('content')
<h1>مرحبًا {{ $me->name }}</h1>
<div class="grid">
  <div class="card stat"><span>طلبات اليوم</span><b>{{ $total }}</b></div>
  <div class="card stat"><span>قيد الانتظار</span><b>{{ ($counts['received'] ?? 0) + ($counts['preparing'] ?? 0) }}</b></div>
  <div class="card stat"><span>متوسط التجهيز اليوم</span><b>{{ $avgPrep ? round($avgPrep / 60, 1).' د' : '—' }}</b></div>
  <div class="card stat"><span>متوسط التقييم (30 يومًا)</span><b>{{ $stars ? number_format($stars, 1).' ★' : '—' }}</b></div>
</div>
@if (collect($checklist)->contains(fn ($c) => ! $c[0]))
<div class="card sp"><h2>إعداد النظام</h2>
  @foreach ($checklist as $label => [$done, $url])<div class="row between"><span>{{ $done ? '✅' : '⬜' }} {{ $label }}</span>@unless ($done)<a class="btn ghost sm" href="{{ $url }}">ابدأ</a>@endunless</div>@endforeach
</div>
@endif
@endsection
