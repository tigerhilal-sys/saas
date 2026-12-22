@extends('layouts.base')
@section('title', $tenant->trade_name)
@push('head')<link rel="stylesheet" href="{{ route('brand', ltrim($tenant->setting('brand_color', '#4A2F1F'), '#')) }}">@endpush
@section('root')
<main class="phone">
  <div class="brandbar">@if ($tenant->setting('logo'))<img src="{{ $tenant->setting('logo') }}" alt=""><br>@endif<b>{{ $tenant->trade_name }}</b><div class="small">{{ $branch->name }}</div></div>
  <x-flash/>
  @if ($open)
    <form class="card sp" method="post" action="{{ route('qr', $branch->public_token) }}">@csrf
      <x-field name="number" label="اكتب رقم طلبك من الفاتورة" class="center" inputmode="numeric" required />
      <button class="btn block lg">تابع طلبي</button>
    </form>
  @else
    <div class="empty sp">المتابعة غير متاحة حاليًا. اسأل الكاشير.</div>
  @endif
</main>
@endsection
