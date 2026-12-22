@extends('layouts.base')
@section('title', 'شاشة النداء — '.$branch->name)
@section('body', 'screen')
@section('root')
<main data-screen="{{ route('screen.data', $token) }}">
  <div class="row between wrap"><div class="logo">{{ $tenant->trade_name }} <span class="small muted">{{ $branch->name }}</span></div><button id="sound" class="btn ghost sm">🔔 تفعيل صوت التنبيه</button></div>
  <div id="off" class="offline hidden">انقطع الاتصال… تتم إعادة المحاولة</div>
  <div class="screen-grid">
    <section><h1>تفضّل لاستلام طلبك</h1><div id="called" class="nums" aria-live="polite"></div></section>
    <section><h2>قيد التجهيز</h2><div id="preparing" class="nums prep"></div></section>
  </div>
</main>
@endsection
@push('scripts')<script src="/assets/screen.js" defer></script>@endpush
