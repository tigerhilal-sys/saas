@extends('layouts.base')
@section('title', 'دخول مالك المنصة')
@section('root')
<div class="narrow"><form class="card" method="post" action="{{ route('admin.login') }}">@csrf<h1>إدارة المنصة</h1><x-flash/>
<x-field name="email" label="البريد" type="email" required autofocus /><x-field name="password" label="كلمة المرور" type="password" required />
<button class="btn block">متابعة</button></form></div>
@endsection
