@extends('layouts.public')
@section('title', 'إنشاء حساب منشأة')
@section('content')
<div class="narrow"><form class="card" method="post" action="{{ route('register') }}">
  @csrf
  <h1>ابدأ مجانًا {{ $trialDays }} يومًا</h1>
  <x-flash/>
  <div class="hidden"><input name="website" tabindex="-1" autocomplete="off" aria-hidden="true"></div>
  <h3>المنشأة</h3>
  <x-field name="name" label="اسم المنشأة" required />
  <x-field name="trade_name" label="الاسم التجاري (يراه عملاؤك)" required />
  <div class="field"><label for="activity">نوع النشاط</label>
    <select id="activity" name="activity_type">@foreach (ACTIVITY_AR as $k => $v)<option value="{{ $k }}" @selected(old('activity_type') === $k)>{{ $v }}</option>@endforeach</select></div>
  <div class="cols"><x-field name="branch_name" label="اسم الفرع الأول" required /><x-field name="city" label="المدينة" required /></div>
  <h3>المسؤول</h3>
  <x-field name="owner_name" label="اسمك" required autocomplete="name" />
  <x-field name="email" label="البريد الإلكتروني" type="email" required autocomplete="email" />
  <x-field name="phone" label="رقم الجوال" type="tel" required placeholder="05XXXXXXXX" class="ltr" />
  <div class="cols"><x-field name="password" label="كلمة المرور" type="password" required autocomplete="new-password" />
  <x-field name="password_confirmation" label="تأكيدها" type="password" required autocomplete="new-password" /></div>
  <p class="small muted">8 أحرف على الأقل، فيها حروف وأرقام.</p>
  <label class="check"><input type="checkbox" name="terms" value="1" required> أوافق على <a href="{{ route('terms') }}">&nbsp;الشروط&nbsp;</a> و<a href="{{ route('privacy') }}">&nbsp;سياسة الخصوصية</a></label>
  <button class="btn blue block lg sp">إنشاء الحساب</button>
</form></div>
@endsection
