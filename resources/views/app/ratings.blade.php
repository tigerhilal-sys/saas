@extends('layouts.app')
@section('title', 'التقييمات')
@section('content')
<h1>التقييمات @if ($avg)<span class="badge">{{ number_format($avg, 1) }} ★</span>@endif</h1>
@if ($ratings->isEmpty())<div class="empty">لا توجد تقييمات بعد. تظهر هنا حين يقيّم العملاء من صفحة المتابعة.</div>@else
<div class="card table"><table><tr><th>التاريخ</th><th>الفرع</th><th>الطلب</th><th>التقييم</th><th>الملاحظة</th></tr>
@foreach ($ratings as $r)<tr><td>{{ dt($r->created_at) }}</td><td>{{ $r->branch }}</td><td>{{ $r->number }}</td><td>{{ str_repeat('★', $r->stars) }}</td><td>{{ $r->comment }}</td></tr>@endforeach</table></div>
{{ $ratings->links('components.pager') }}@endif
@endsection
