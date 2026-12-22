@extends('layouts.base')
@section('root')
<header class="top"><div class="wrap row between">
  <a class="logo" href="{{ route('home') }}"><img src="/assets/icon-192.png" alt="">حاضر نداء</a>
  <div class="row"><a class="btn ghost" href="{{ route('login') }}">تسجيل الدخول</a><a class="btn blue" href="{{ route('register') }}">ابدأ مجانًا</a></div>
</div></header>
@yield('content')
<footer class="wrap small muted row between"><span>حاضر نداء © {{ date('Y') }} — من منظومة حاضر</span>
<span class="row"><a href="{{ route('terms') }}">الشروط</a><a href="{{ route('privacy') }}">الخصوصية</a></span></footer>
@endsection
