@extends('layouts.base')
@section('title', $tenant->trade_name)
@push('head')@include('customer.head', ['manifest' => route('qr.manifest', $branch->public_token)])@endpush
@section('root')
<main class="phone">
  <div class="brandbar">@if ($tenant->setting('logo'))<img src="{{ $tenant->setting('logo') }}" alt=""><br>@endif<b>{{ $tenant->trade_name }}</b><div class="small">{{ $branch->name }}</div></div>
  <x-flash/>
  @if ($claim)
    <form class="card sp" method="post" action="{{ route('qr.claim', $branch->public_token) }}" @if ($auto) data-auto @endif>@csrf
      <input type="hidden" name="session" value="{{ $claim }}">
      <p>{{ $auto ? 'جارٍ ربط جوالك بطلبك…' : 'وصلت فاتورة جديدة على هذا الرمز.' }}</p>
      <button class="btn block lg">{{ $auto ? 'تابع طلبي' : 'هذا طلبي الجديد، اربطه' }}</button>
    </form>
  @endif
  @if ($mine && ! $auto)
    <a class="btn block lg sp" href="{{ $mine->trackingUrl() }}">تابع طلبك رقم {{ $mine->number }}</a>
  @endif
  @unless ($auto)
    @if ($open)
      <form class="card sp" method="post" action="{{ route('qr', $branch->public_token) }}">@csrf
        <x-field name="number" label="اكتب رقم طلبك من الفاتورة" class="center" inputmode="numeric" required />
        <button class="btn block lg">تابع طلبي</button>
      </form>
    @elseif (! $smart)
      <div class="empty sp">المتابعة غير متاحة حاليًا. اسأل الكاشير.</div>
    @endif
    @if ($smart)<p class="small muted sp">لطلب جديد: امسح رمز الستاند خلال {{ $window }} ثانية من استلام فاتورتك، أو اطلب من الكاشير رمز طلبك.</p>@endif
    @if ($install)@include('customer.install')@endif
  @endunless
</main>
@endsection
@push('scripts')<script src="/assets/pwa.js" defer></script><script src="/assets/claim.js" defer></script>@endpush
