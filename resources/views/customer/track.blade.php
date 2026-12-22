@extends('layouts.base')
@section('title', 'طلب '.$order->number)
@push('head')<link rel="stylesheet" href="{{ route('brand', ltrim($tenant->setting('brand_color', '#4A2F1F'), '#')) }}"><link rel="manifest" href="{{ route('track.manifest', $token) }}"><meta name="apple-mobile-web-app-capable" content="yes"><link rel="apple-touch-icon" href="/assets/icon-192.png">@endpush
@section('root')
<main class="phone" data-track="{{ route('track.status', $token) }}" data-push="{{ route('track.push', $token) }}" data-vapid="{{ $vapid }}" data-calls="{{ $order->call_count }}">
  <div class="brandbar">@if ($tenant->setting('logo'))<img src="{{ $tenant->setting('logo') }}" alt=""><br>@endif<b>{{ $tenant->trade_name }}</b><div class="small">{{ $branch->name }}</div></div>
  @if ($tenant->setting('welcome'))<p>{{ $tenant->setting('welcome') }}</p>@endif
  <p class="muted sp">رقم طلبك</p>
  <div class="bignum">{{ $order->number }}</div>
  <div id="status" class="status {{ $order->status }}" role="status" aria-live="assertive">{{ STATUS_AR[$order->status] }}</div>
  @if ($vapid)<button id="push-btn" class="btn block lg sp">نبّهني عند الجاهزية</button>@endif
  <p id="push-note" class="small muted">أبقِ الصفحة مفتوحة لمتابعة الحالة مباشرة.</p>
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
@push('scripts')<script src="/assets/track.js" defer></script>@endpush
