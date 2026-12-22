@extends('layouts.base')
@section('title', 'الحساب موقوف')
@section('root')
<div class="narrow"><div class="card center"><h2>حساب المنشأة موقوف</h2><p>تواصل مع دعم حاضر.</p><form method="post" action="{{ route('logout') }}">@csrf<button class="btn">خروج</button></form></div></div>
@endsection
