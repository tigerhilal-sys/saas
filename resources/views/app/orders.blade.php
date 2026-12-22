@extends('layouts.app')
@section('title', 'الطلبات')
@section('content')
<div class="row between"><h1>الطلبات</h1>@include('app.partials.branch-picker')</div>
<form class="card row" method="post" action="{{ route('app.orders.store') }}" data-ajax data-reset>@csrf
  <input type="hidden" name="branch" value="{{ $branch->id }}">
  <input name="number" placeholder="رقم الطلب (تلقائي)" aria-label="رقم الطلب" class="ltr" inputmode="numeric">
  <input name="phone" type="tel" placeholder="جوال العميل (اختياري)" aria-label="جوال العميل">
  <button class="btn blue">＋ طلب جديد</button>
  <a id="last-order" class="btn ghost hidden" target="_blank"></a>
</form>
<div class="sp" data-poll="{{ route('app.orders.board', ['branch' => $branch->id]) }}">@include('app.partials.board')</div>
@endsection
