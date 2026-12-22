@extends('layouts.public')
@section('title', 'استعادة كلمة المرور')
@section('content')
<div class="narrow"><form class="card" method="post" action="{{ route('password.forgot') }}">@csrf<h1>استعادة كلمة المرور</h1><x-flash/>
<x-field name="email" label="البريد الإلكتروني" type="email" required /><button class="btn block">أرسل الرابط</button></form></div>
@endsection
