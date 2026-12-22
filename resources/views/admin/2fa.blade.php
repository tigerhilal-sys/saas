@extends('layouts.base')
@section('title', 'التحقق الثنائي')
@section('root')
<div class="narrow"><form class="card center" method="post" action="{{ route('admin.2fa') }}">@csrf<h1>التحقق الثنائي</h1><x-flash/>
@if ($setup)<p>امسح الرمز بتطبيق مصادقة (مرة واحدة)، ثم أدخل الرمز الظاهر.</p><img class="qr" src="{{ $setup['qr'] }}" alt="TOTP QR"><p class="small ltr muted">{{ $setup['secret'] }}</p>@endif
<x-field name="code" label="الرمز" inputmode="numeric" maxlength="6" class="ltr center" autocomplete="one-time-code" required autofocus />
<button class="btn block">دخول</button></form></div>
@endsection
