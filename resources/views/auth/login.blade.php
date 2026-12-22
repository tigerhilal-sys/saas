@extends('layouts.public')
@section('title', 'تسجيل الدخول')
@section('content')
<div class="narrow"><form class="card" method="post" action="{{ route('login') }}">
  @csrf<h1>تسجيل الدخول</h1><x-flash/>
  <x-field name="email" label="البريد الإلكتروني" type="email" required autofocus autocomplete="username" />
  <x-field name="password" label="كلمة المرور" type="password" required autocomplete="current-password" />
  <button class="btn block lg">دخول</button>
  <div class="row between sp small"><a href="{{ route('password.forgot') }}">نسيت كلمة المرور؟</a><a href="{{ route('register') }}">منشأة جديدة</a></div>
</form></div>
@endsection
