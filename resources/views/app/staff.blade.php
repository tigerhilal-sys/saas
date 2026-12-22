@extends('layouts.app')
@section('title', 'الموظفون')
@section('content')
<h1>الموظفون <span class="badge">{{ $users->where('is_active', true)->count() }}@if ($me->role === 'owner') / {{ $max }}@endif</span></h1>
<div class="card table"><table>
  <tr><th>الاسم</th><th>البريد</th><th>الدور والفرع</th></tr>
  @foreach ($users as $u)
    <tr><td>{{ $u->name }} @unless ($u->is_active)<span class="badge disabled">معطل</span>@endunless</td><td class="ltr">{{ $u->email }}</td><td>
      @if (in_array($u->role, $roles))
        <form class="row" method="post" action="{{ route('app.staff.update', $u->id) }}">@csrf
          <select name="role" aria-label="الدور">@foreach ($roles as $r)<option value="{{ $r }}" @selected($u->role === $r)>{{ ROLE_AR[$r] }}</option>@endforeach</select>
          <select name="branch_id" aria-label="الفرع">@if ($me->role === 'owner')<option value="">كل الفروع</option>@endif @foreach ($branches as $b)<option value="{{ $b->id }}" @selected($u->branch_id === $b->id)>{{ $b->name }}</option>@endforeach</select>
          <input type="password" name="password" placeholder="كلمة مرور جديدة" aria-label="كلمة مرور جديدة" autocomplete="new-password">
          <label class="check"><input type="checkbox" name="is_active" value="1" @checked($u->is_active)> مفعّل</label>
          <button class="btn sm">حفظ</button></form>
      @else {{ ROLE_AR[$u->role] }} @endif
    </td></tr>
  @endforeach
</table></div>
<form class="card sp" method="post" action="{{ route('app.staff') }}">@csrf<h3>موظف جديد</h3>
  <div class="cols"><x-field name="name" label="الاسم" required /><x-field name="email" label="البريد (للدخول)" type="email" required />
  <x-field name="password" label="كلمة مرور أولية" type="password" required autocomplete="new-password" />
  <div class="field"><label>الدور<select name="role">@foreach ($roles as $r)<option value="{{ $r }}">{{ ROLE_AR[$r] }}</option>@endforeach</select></label></div>
  <div class="field"><label>الفرع<select name="branch_id">@if ($me->role === 'owner')<option value="">كل الفروع</option>@endif @foreach ($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select></label></div></div>
  @if ($me->role === 'owner')<p class="small muted">المدير يجب أن يُربط بفرع واحد ولا يرى غيره.</p>@else<p class="small muted">يُربط الموظف بفرعك تلقائيًا.</p>@endif
  <button class="btn blue">إضافة</button></form>
@endsection
