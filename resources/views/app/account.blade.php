@extends('layouts.app')
@section('title', 'إعدادات الحساب')
@section('content')
<h1>إعدادات الحساب</h1>
<form class="card" method="post" action="{{ route('app.account') }}">@csrf
  <p class="muted">{{ $me->email }} · {{ ROLE_AR[$me->role] }}</p>
  <x-field name="name" label="الاسم" :value="$me->name" required />
  <x-field name="current_password" label="كلمة المرور الحالية (لتغييرها فقط)" type="password" autocomplete="current-password" />
  <x-field name="password" label="كلمة المرور الجديدة" type="password" autocomplete="new-password" />
  <x-field name="password_confirmation" label="تأكيدها" type="password" autocomplete="new-password" />
  <button class="btn">حفظ</button></form>
@endsection
