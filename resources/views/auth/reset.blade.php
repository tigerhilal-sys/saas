@extends('layouts.public')
@section('title', 'كلمة مرور جديدة')
@section('content')
<div class="narrow"><form class="card" method="post" action="{{ request()->fullUrl() }}">@csrf<h1>كلمة مرور جديدة</h1><x-flash/>
<x-field name="password" label="كلمة المرور" type="password" required /><x-field name="password_confirmation" label="تأكيدها" type="password" required />
<button class="btn block">حفظ</button></form></div>
@endsection
