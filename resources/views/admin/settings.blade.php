@extends('layouts.admin')
@section('title', 'إعدادات المنصة')
@section('content')
<h1>إعدادات المنصة</h1>
<form class="card" method="post" action="{{ route('admin.settings') }}">@csrf
  <h2>الأسعار</h2>
  <label class="check"><input type="checkbox" name="pricing_published" value="1" @checked($s['pricing_published'])> <b>&nbsp;أعتمد الأسعار وأنشرها للعملاء</b> (يفتح الاشتراك)</label>
  <h2 class="sp">التجربة والاشتراك</h2>
  <div class="cols">
    <x-field name="trial_days" label="أيام التجربة المجانية" type="number" :value="$s['trial_days']" />
    <div class="field"><label>حدود التجربة حسب باقة<select name="trial_plan">@foreach ($plans as $p)<option value="{{ $p->code }}" @selected($s['trial_plan'] === $p->code)>{{ $p->name }}</option>@endforeach</select></label></div>
    <x-field name="grace_days" label="أيام السماح بعد انتهاء الاشتراك" type="number" :value="$s['grace_days']" />
    <x-field name="reminder_days" label="أيام التذكير قبل الانتهاء" :value="implode(',', $s['reminder_days'])" class="ltr" />
    <x-field name="recall_cooldown" label="مهلة إعادة النداء (ثانية)" type="number" :value="$s['recall_cooldown']" />
    <x-field name="support_email" label="بريد الدعم" type="email" :value="$s['support_email']" />
    <x-field name="sms_pack_size" label="حجم حزمة SMS" type="number" :value="$s['sms_pack_size']" />
    <x-field name="sms_pack_price" label="سعر الحزمة (ر.س)" type="number" step="any" :value="$s['sms_pack_price'] / 100" />
  </div>
  <h2 class="sp">بيانات البائع والضريبة</h2>
  <div class="alert warn">لا تُحتسب ضريبة إلا بعد إدخال رقم ضريبي صحيح. تأكد من التزامات الفوترة الإلكترونية (المرحلة الثانية) مع محاسبك قبل الإطلاق.</div>
  <div class="cols">
    <x-field name="seller_name" label="الاسم النظامي للبائع" :value="$s['seller_name']" required />
    <x-field name="seller_vat_number" label="الرقم الضريبي" :value="$s['seller_vat_number']" class="ltr" />
    <x-field name="seller_cr_number" label="السجل التجاري" :value="$s['seller_cr_number']" class="ltr" />
    <x-field name="seller_address" label="العنوان" :value="$s['seller_address']" />
  </div>
  <label class="check"><input type="checkbox" name="prices_include_vat" value="1" @checked($s['prices_include_vat'])> الأسعار المعروضة شاملة الضريبة</label>
  <button class="btn sp">حفظ الإعدادات</button>
</form>
<form class="card sp" method="post" action="{{ route('admin.password') }}">@csrf<h2>كلمة مرور المالك</h2>
  <div class="cols"><x-field name="current_password" label="الحالية" type="password" required /><x-field name="password" label="الجديدة" type="password" required /><x-field name="password_confirmation" label="تأكيدها" type="password" required /></div>
  <button class="btn">تغيير</button></form>
@endsection
