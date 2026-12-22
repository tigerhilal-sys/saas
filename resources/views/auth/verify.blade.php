@extends('layouts.public')
@section('title', 'التحقق')
@section('content')
<div class="narrow"><div class="card">
  <h1>تحقق من بريدك</h1><x-flash/>
  <p>أرسلنا رمزًا من 6 أرقام إلى <b class="ltr">{{ $email }}</b>. تبدأ تجربتك بعد التحقق.</p>
  <form method="post" action="{{ route('verify') }}">@csrf
    <x-field name="code" label="رمز التحقق" inputmode="numeric" maxlength="6" autocomplete="one-time-code" class="ltr center" required />
    <button class="btn blue block">تحقق</button></form>
  <div class="row between sp">
    <form method="post" action="{{ route('verify.resend') }}">@csrf<button class="btn ghost sm">إعادة الإرسال</button></form>
    <form method="post" action="{{ route('logout') }}">@csrf<button class="btn ghost sm">خروج</button></form>
  </div>
</div></div>
@endsection
