@extends('layouts.app')
@section('title', 'الفروع')
@section('content')
<h1>{{ $me->role === 'owner' ? 'الفروع' : 'فرعي' }} @if ($me->role === 'owner')<span class="badge">{{ $branches->where('is_active', true)->count() }} / {{ $max }}</span>@endif</h1>
<div class="grid2">@foreach ($branches as $b)
  <form class="card" method="post" action="{{ route('app.branches.update', $b->id) }}">@csrf
    <div class="field"><label>الاسم<input name="name" value="{{ $b->name }}" required></label></div>
    <div class="field"><label>المدينة<input name="city" value="{{ $b->city }}" required></label></div>
    <label class="check"><input type="checkbox" name="is_active" value="1" @checked($b->is_active) @disabled($me->role !== 'owner')> مفعّل</label>
    @if ($me->role !== 'owner' && $b->is_active)<input type="hidden" name="is_active" value="1">@endif
    <button class="btn sm sp">حفظ</button>
  </form>@endforeach
  @if ($me->role === 'owner')
  <form class="card" method="post" action="{{ route('app.branches') }}">@csrf<h3>فرع جديد</h3>
    <x-field name="name" label="اسم الفرع" required /><x-field name="city" label="المدينة" required /><button class="btn blue">إضافة</button></form>
  @endif
</div>
@endsection
