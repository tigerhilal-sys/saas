@extends('layouts.base')
@section('title', 'محاكي الدفع')
@section('root')
<div class="narrow"><div class="card center"><div class="alert warn">محاكي اختبار محلي — ليست بوابة دفع ولا تُنقل أي أموال.</div>
<h2>{{ money($payment->total) }}</h2><p class="ltr muted">{{ $payment->reference }}</p>
<form method="post" action="{{ route('app.billing.simulator', $payment->reference) }}">@csrf
<button class="btn ok block" name="result" value="paid">محاكاة دفع ناجح</button><button class="btn bad block sp" name="result" value="failed">محاكاة دفع فاشل</button></form></div></div>
@endsection
