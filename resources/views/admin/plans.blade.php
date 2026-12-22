@extends('layouts.admin')
@section('title', 'الباقات والأسعار')
@section('content')
<h1>الباقات والأسعار <span class="badge {{ $published ? 'active' : 'pending' }}">{{ $published ? 'منشورة' : 'مسودة غير منشورة' }}</span></h1>
<p class="muted">الأسعار بالريال. التعديل لا يغير اشتراكًا مدفوعًا حتى نهاية مدته.</p>
<div class="grid2">@foreach ($plans->concat([null]) as $p)
  <form class="card" method="post" action="{{ route('admin.plans') }}">@csrf
    <h3>{{ $p ? $p->name : 'باقة جديدة' }}</h3>@if ($p)<input type="hidden" name="id" value="{{ $p->id }}">@endif
    <div class="cols">
      @foreach (['code' => ['الرمز', $p?->code, 'text'], 'name' => ['الاسم', $p?->name, 'text'], 'price_monthly' => ['السعر الشهري', $p ? $p->price_monthly / 100 : '', 'number'], 'price_yearly' => ['السعر السنوي', $p ? $p->price_yearly / 100 : '', 'number'], 'max_branches' => ['الفروع', $p?->max_branches, 'number'], 'max_staff' => ['المستخدمون', $p?->max_staff, 'number'], 'max_orders_month' => ['حد الطلبات شهريًا (فارغ = بلا حد)', $p?->max_orders_month, 'number'], 'sms_month' => ['رسائل SMS شهريًا', $p?->sms_month ?? 0, 'number'], 'sort' => ['الترتيب', $p?->sort ?? 9, 'number']] as $name => [$label, $value, $type])
        <div class="field"><label>{{ $label }}<input type="{{ $type }}" name="{{ $name }}" value="{{ $value }}" step="any"></label></div>
      @endforeach
    </div>
    <div class="field"><label>الوصف<input name="description" value="{{ $p?->description }}"></label></div>
    <label class="check"><input type="checkbox" name="f_pos" value="1" @checked($p?->features['pos'] ?? false)> ربط أنظمة الكاشير</label>
    <fieldset><legend class="small">الأنظمة المتاحة في الباقة</legend>
      @foreach (\App\Http\Controllers\Admin\ConfigController::connectorKeys() as $key)
        <label class="check"><input type="checkbox" name="f_providers[]" value="{{ $key }}" @checked(! isset($p?->features['pos_providers']) || in_array($key, $p->features['pos_providers'], true))> {{ \App\Pos\Hub::CONNECTORS[$key]::label() }}</label>
      @endforeach
    </fieldset>
    <label class="check"><input type="checkbox" name="is_active" value="1" @checked($p?->is_active ?? true)> متاحة</label>
    <button class="btn sm sp">حفظ</button>
  </form>@endforeach
</div>
<h2 class="sp2">الكوبونات والعروض</h2>
<form class="card" method="post" action="{{ route('admin.coupons') }}">@csrf
  <div class="cols">
    <x-field name="code" label="الرمز" required /><x-field name="description" label="الوصف" />
    <div class="field"><label>النوع<select name="type"><option value="percent">نسبة %</option><option value="fixed">مبلغ (ر.س)</option></select></label></div>
    <x-field name="value" label="القيمة" type="number" required step="any" />
    <div class="field"><label>الباقة<select name="plan_id"><option value="">كل الباقات</option>@foreach ($plans as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></label></div>
    <div class="field"><label>الدورة<select name="period"><option value="">الكل</option><option value="monthly">شهري</option><option value="yearly">سنوي</option></select></label></div>
    <x-field name="starts_at" label="من" type="date" /><x-field name="ends_at" label="إلى" type="date" /><x-field name="max_redemptions" label="أقصى عدد استخدامات" type="number" />
  </div>
  <label class="check"><input type="checkbox" name="auto_apply" value="1"> عرض ترويجي يُطبق تلقائيًا دون إدخال رمز</label>
  <button class="btn sp">إضافة</button>
</form>
@if ($coupons->count())<div class="card table sp"><table><tr><th>الرمز</th><th>الخصم</th><th>المدة</th><th>تلقائي</th><th></th></tr>@foreach ($coupons as $c)<tr><td class="ltr">{{ $c->code }}</td><td>{{ $c->type === 'percent' ? $c->value.'%' : money($c->value) }}</td><td class="small">{{ $c->starts_at ? dt($c->starts_at, 'Y-m-d') : '—' }} ← {{ $c->ends_at ? dt($c->ends_at, 'Y-m-d') : '—' }}</td><td>{{ $c->auto_apply ? 'نعم' : 'لا' }}</td><td><form method="post" action="{{ route('admin.coupons.toggle', $c->id) }}">@csrf<button class="btn ghost sm">{{ $c->is_active ? 'إيقاف' : 'تفعيل' }}</button></form></td></tr>@endforeach</table></div>@endif
@endsection
