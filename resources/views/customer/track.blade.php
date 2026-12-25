@extends('layouts.base')
@section('title', 'طلب '.$order->number)
@push('head')@include('customer.head', ['manifest' => route('track.manifest', $token)])@endpush
@section('root')
<main class="phone" data-track="{{ route('track.status', $token) }}" data-push="{{ route('track.push', $token) }}" data-vapid="{{ $vapid }}" data-calls="{{ $order->call_count }}" data-status="{{ $order->status }}" data-home="{{ route('qr.home', $branch->public_token) }}">
  <div class="brandbar">@if ($tenant->setting('logo'))<img src="{{ $tenant->setting('logo') }}" alt=""><br>@endif<b>{{ $tenant->trade_name }}</b><div class="small">{{ $branch->name }}</div></div>
  <x-flash/>
  @if ($tenant->setting('welcome'))<p>{{ $tenant->setting('welcome') }}</p>@endif
  <p class="muted sp">رقم طلبك</p>
  <div class="bignum">{{ $order->number }}</div>
  <div id="status" class="status {{ $order->status }}" role="status" aria-live="assertive">{{ STATUS_AR[$order->status] }}</div>
  <div id="done" class="card sp hidden" role="status">
    <h2>{{ $thanks }}</h2>
    <p id="countdown" class="small muted">نعيدك إلى الصفحة الرئيسية خلال <b id="count">3</b> ثوانٍ…</p>
    <a class="btn ghost block" href="{{ route('qr.home', $branch->public_token) }}">العودة الآن</a>
  </div>
  @if ($vapid)<button id="push-btn" class="btn block lg sp">فعّل التنبيهات حتى يصلك النداء</button>@endif
  <p id="push-note" class="small muted" aria-live="polite">أبقِ الصفحة مفتوحة لمتابعة الحالة مباشرة.</p>
  <a id="home" @class(['btn ghost block sp', 'hidden' => $order->status !== 'cancelled']) href="{{ route('qr.home', $branch->public_token) }}">الصفحة الرئيسية</a>
  @if ($install)@include('customer.install')@endif
  <div id="rate" class="card sp @unless (in_array($order->status, ['ready','called','delivered'])) hidden @endunless">
    @if ($rated)<p>شكرًا لتقييمك 🌟</p>@else
    <form method="post" action="{{ route('track.rate', $token) }}">@csrf
      <h3>كيف كانت تجربتك؟</h3>
      <div class="stars">@for ($i = 5; $i >= 1; $i--)<input type="radio" id="s{{ $i }}" name="stars" value="{{ $i }}" required><label for="s{{ $i }}" title="{{ $i }}">★</label>@endfor</div>
      <textarea name="comment" rows="2" maxlength="500" placeholder="ملاحظة (اختياري)" aria-label="ملاحظة"></textarea>
      <button class="btn block sp">إرسال التقييم</button>
    </form>@endif
  </div>
</main>
@endsection
@push('scripts')<script src="/assets/pwa.js" defer></script><script src="/assets/track.js" defer></script>@endpush
