@extends('layouts.base')
@section('title', 'الدفع الآمن')
@section('root')
<div class="narrow"><h2 class="center">{{ money($payment->total) }}</h2>
<form action="{{ route('app.billing.return', $payment->reference) }}" class="paymentWidgets" data-brands="MADA VISA MASTER"></form></div>
@endsection
@push('scripts')<script src="{{ $script }}"></script>@endpush
