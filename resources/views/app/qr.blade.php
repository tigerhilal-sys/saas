@extends('layouts.app')
@section('title', 'QR')
@section('content')
<div class="row between noprint"><h1>رموز QR للفروع</h1><button class="btn" data-print type="button">طباعة</button></div>
<p class="alert noprint">هذا هو رمز الستاند: اطبعه مرة واحدة. كل فاتورة جديدة تفتح ربط الجوال منه لمدة قصيرة (تضبطها في «تجربة العميل»).</p>
<div class="grid">@foreach ($branches as $b)
  <div class="card center"><h2>{{ $tenant->trade_name }}</h2><p>{{ $b->name }}</p>
    <img class="qr" alt="QR {{ $b->name }}" src="{{ \App\Http\Controllers\Tenant\ManageController::qrSvg(route('qr', $b->public_token)) }}">
    <p><b>امسح الرمز وتابع طلبك</b></p><p class="small ltr muted noprint">{{ route('qr', $b->public_token) }}</p></div>
@endforeach</div>
@endsection
