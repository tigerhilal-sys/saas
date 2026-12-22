@extends('layouts.admin')
@section('title', 'الفواتير')
@section('content')
<h1>الفواتير</h1>
@if ($invoices->isEmpty())<div class="empty">لا فواتير.</div>@else<div class="card table"><table><tr><th>الرقم</th><th>التاريخ</th><th>العميل</th><th>الصافي</th><th>الضريبة</th><th>الإجمالي</th></tr>
@foreach ($invoices as $i)<tr><td class="ltr"><a href="{{ route('admin.invoice', $i->id) }}">{{ $i->number }}</a></td><td>{{ dt($i->issued_at, 'Y-m-d') }}</td><td>{{ json_decode($i->buyer)->name }}</td><td>{{ money($i->net) }}</td><td>{{ money($i->vat) }}</td><td>{{ money($i->total) }}</td></tr>@endforeach</table></div>{{ $invoices->links('components.pager') }}@endif
@endsection
