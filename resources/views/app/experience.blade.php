@extends('layouts.app')
@section('title', 'تجربة العميل')
@section('content')
<h1>تجربة العميل</h1>
<form class="card" method="post" action="{{ route('app.experience') }}">@csrf
  <h2>رمز الستاند</h2>
  <label class="check"><input type="checkbox" name="qr_smart" value="1" @checked($v['qr_smart'])> كل فاتورة جديدة تفتح ربط الجوال من رمز الفرع لمدة قصيرة</label>
  <x-field name="qr_window" label="مدة المسح بالثواني (5 إلى 300)" type="number" min="5" max="300" :value="$v['qr_window']" required />
  <label class="check"><input type="checkbox" name="qr_manual" value="1" @checked($v['qr_manual'])> الطلبات المدخلة يدويًا تفتح المسح أيضًا</label>
  <p class="small muted">انتهاء المدة يغلق الربط من الرمز فقط. الطلب يبقى ويمكن نداؤه. وإن كان «البحث برقم الطلب» مفعّلًا في إعدادات الهوية فيستطيع العميل المتابعة به بعد انتهاء المدة.</p>

  <h2 class="sp2">التطبيق والإشعارات</h2>
  <label class="check"><input type="checkbox" name="pwa_install" value="1" @checked($v['pwa_install'])> اعرض على العميل «أضف حاضر نداء إلى الشاشة الرئيسية»</label>
  <label class="check"><input type="checkbox" name="push_enabled" value="1" @checked($v['push_enabled'])> إشعارات الجوال مفعّلة</label>
  <p class="sp small muted">أرسل إشعارًا عند:</p>
  <label class="check"><input type="checkbox" name="push_called" value="1" @checked($v['push_called'])> النداء وإعادة النداء</label>
  <label class="check"><input type="checkbox" name="push_preparing" value="1" @checked($v['push_preparing'])> بدء التجهيز</label>
  <label class="check"><input type="checkbox" name="push_ready" value="1" @checked($v['push_ready'])> جاهز (قبل النداء)</label>

  <h2 class="sp2">النصوص</h2>
  <x-field name="text_called" label="إشعار النداء" :value="$v['text_called']" maxlength="140" />
  <x-field name="text_update" label="إشعار تحديث الحالة" :value="$v['text_update']" maxlength="140" />
  <x-field name="text_thanks" label="رسالة الشكر بعد الاستلام" :value="$v['text_thanks']" maxlength="140" />
  <p class="small muted">تظهر الإشعارات على شاشة الجوال المقفلة: لا تكتب فيها بيانات خاصة. اترك الحقل فارغًا للنص الافتراضي.</p>
  <button class="btn blue sp">حفظ</button>
</form>
@endsection
