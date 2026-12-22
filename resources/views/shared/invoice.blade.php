@extends('layouts.base')
@section('title', $invoice->number)
@section('root')
<div class="invoice">
  <div class="row between noprint"><a class="btn ghost" href="{{ $back }}">رجوع</a><button class="btn" data-print type="button">طباعة / PDF</button></div>
  <h1 class="sp">{{ $invoice->is_tax_invoice ? 'فاتورة ضريبية مبسطة' : 'إيصال دفع' }}</h1>
  <div class="row between"><div><b>{{ $invoice->seller['name'] }}</b><br>@if ($invoice->seller['vat_number'])الرقم الضريبي: {{ $invoice->seller['vat_number'] }}<br>@endif @if ($invoice->seller['cr_number'])السجل التجاري: {{ $invoice->seller['cr_number'] }}<br>@endif {{ $invoice->seller['address'] }}</div>
  <div>رقم: <b class="ltr">{{ $invoice->number }}</b><br>التاريخ: {{ dt($invoice->issued_at) }}<br>العميل: {{ $invoice->buyer['name'] }}<br><span class="ltr">{{ $invoice->buyer['email'] }}</span></div></div>
  <table class="sp"><tr><th>البيان</th><th>السعر</th><th>خصم</th><th>رصيد</th><th>الصافي</th></tr>
  @foreach ($invoice->lines as $l)<tr><td>{{ $l['title'] }}</td><td>{{ money($l['list_price']) }}</td><td>{{ money($l['discount']) }}</td><td>{{ money($l['credit']) }}</td><td>{{ money($l['net']) }}</td></tr>@endforeach</table>
  <table class="sp"><tr><td>الإجمالي قبل الضريبة</td><td>{{ money($invoice->net) }}</td></tr><tr><td>ضريبة القيمة المضافة ({{ $invoice->vat_rate + 0 }}%)</td><td>{{ money($invoice->vat) }}</td></tr><tr><th>الإجمالي</th><th>{{ money($invoice->total) }}</th></tr></table>
  @if ($qr)<div class="center"><img class="qr" src="{{ $qr }}" alt="QR الفاتورة"></div>@endif
</div>
@endsection
@push('scripts')<script src="/assets/app.js" defer></script>@endpush
