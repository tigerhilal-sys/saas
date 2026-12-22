@extends('layouts.app')
@section('title', 'إعدادات الهوية')
@section('content')
<h1>إعدادات الهوية</h1>
<form class="card" method="post" action="{{ route('app.identity') }}" enctype="multipart/form-data">@csrf
  <x-field name="trade_name" label="الاسم التجاري" :value="$tenant->trade_name" required />
  <x-field name="brand_color" label="لون الهوية" type="color" :value="$tenant->setting('brand_color', '#4A2F1F')" />
  <x-field name="welcome" label="رسالة ترحيب للعميل" :value="$tenant->setting('welcome')" maxlength="140" />
  <div class="field"><label>الشعار (PNG/JPG/WebP، حتى 200KB)<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
    @if ($tenant->setting('logo'))<img class="qr" src="{{ $tenant->setting('logo') }}" alt="الشعار الحالي"><label class="check"><input type="checkbox" name="remove_logo" value="1"> حذف الشعار</label>@endif</div>
  <div class="field"><label>ترقيم الطلبات<select name="numbering"><option value="daily" @selected($tenant->setting('numbering') === 'daily')>يبدأ من 1 كل يوم</option><option value="continuous" @selected($tenant->setting('numbering') === 'continuous')>متسلسل دائمًا</option></select></label></div>
  <label class="check"><input type="checkbox" name="number_lookup" value="1" @checked($tenant->setting('number_lookup', true))> السماح للعميل بالبحث برقم الطلب من رمز الفرع</label>
  <label class="check"><input type="checkbox" name="sms_enabled" value="1" @checked($tenant->setting('sms_enabled'))> إرسال SMS عند النداء (ضمن رصيد الباقة أو الحزم)</label>
  <button class="btn blue sp">حفظ</button>
</form>
@endsection
