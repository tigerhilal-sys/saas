@extends('layouts.app')
@section('title', 'شاشة النداء')
@section('content')
<h1>شاشة النداء</h1>
<p class="muted">افتح رابط الفرع على التلفاز أو التابلت في الصالة. لا يحتاج تسجيل دخول، ويعرض الأرقام فقط.</p>
<div class="grid">@foreach ($branches as $b)
  <div class="card"><h3>{{ $b->name }}</h3><a class="btn block" href="{{ route('screen', $b->screen_token) }}" target="_blank">فتح الشاشة</a>
    <p class="small ltr muted">{{ route('screen', $b->screen_token) }}</p>
    @if ($me->hasRole('owner','manager'))<form method="post" action="{{ route('app.branches.update', $b->id) }}" data-confirm="سيتوقف الرابط الحالي. متابعة؟">@csrf<input type="hidden" name="action" value="rotate"><button class="btn ghost sm">تغيير الرابط</button></form>@endif
  </div>@endforeach</div>
@endsection
