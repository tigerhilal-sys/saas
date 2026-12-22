@extends('layouts.admin')
@section('title', 'تكاملات POS')
@section('content')
<h1>تكاملات POS وحالتها</h1>
<p class="muted">فعّل الأنظمة وأدخل مفاتيح تطبيق المنصة المركزية. حسابات المنشآت لدى المزودين تربطها كل منشأة بنفسها، ولا تظهر لك مفاتيحها. توزيع الأنظمة على الباقات من صفحة <a href="{{ route('admin.plans') }}">الباقات</a>.</p>
<div class="grid2">@foreach ($providers as $key => $p)
  <div class="card">
    <div class="row between"><h3>{{ $p['class']::label() }}</h3>
      @if (! $p['available'])<span class="badge pending">بانتظار المزود</span>@else<span class="badge {{ $p['enabled'] ? 'active' : 'disabled' }}">{{ $p['enabled'] ? 'مفعّل' : 'معطل' }}</span>@endif</div>
    <p class="small muted">{{ $p['class']::notes() }}</p>
    @if ($p['available'])
      <p class="small">مصادقة المنشأة: {{ $p['class']::auth() }}<br>الباقات: {{ $p['plans'] ?: 'لا توجد' }}</p>
      <form method="post" action="{{ route('admin.pos.save', $key) }}">@csrf
        @if ($p['class']::appFields())
          <p class="small">عنوان إعادة التوجيه (سجّله في تطبيقك لدى المزود):<code class="secret">{{ route('app.pos.oauth.callback', $key) }}</code></p>
          @foreach ($p['class']::appFields() as $field => $label)
            <div class="field"><label>{{ $label }}<input class="ltr" type="password" name="keys[{{ $field }}]" autocomplete="new-password" placeholder="{{ in_array($field, $p['saved']) ? 'محفوظ' : 'غير مضبوط' }}"></label></div>
          @endforeach
          <div class="field"><label>البيئة<select name="mode"><option value="sandbox" @selected($p['mode'] === 'sandbox')>Sandbox</option><option value="production" @selected($p['mode'] === 'production')>Production</option></select></label></div>
        @endif
        <label class="check"><input type="checkbox" name="is_enabled" value="1" @checked($p['enabled'])> متاح للمنشآت</label>
        <button class="btn sm sp">حفظ</button>
      </form>
    @endif
  </div>@endforeach</div>
<h2 class="sp2">حالة الاتصالات</h2>
<div class="card table"><table><tr><th>المزود</th><th>الحالة</th><th>العدد</th></tr>@forelse ($summary as $s)<tr><td>{{ $s->provider }}</td><td><span class="badge {{ $s->status }}">{{ $s->status }}</span></td><td>{{ $s->n }}</td></tr>@empty<tr><td colspan="3" class="muted">لا اتصالات بعد.</td></tr>@endforelse</table></div>
<div class="card table sp"><h2>اتصالات متعثرة</h2><table>@forelse ($broken as $b)<tr><td><a href="{{ route('admin.tenant', $b->tenant_id) }}">{{ $b->name }}</a></td><td>{{ $b->provider }}</td><td><span class="badge {{ $b->status }}">{{ $b->status }}</span></td><td class="small">آخر نجاح {{ dt($b->last_success_at) }} · آخر خطأ {{ dt($b->last_error_at) }}</td></tr>@empty<tr><td class="muted">لا يوجد.</td></tr>@endforelse</table></div>
<div class="card table sp"><h2>سجل الأخطاء</h2><table>@forelse ($errors_log as $l)<tr><td class="small">{{ dt($l->created_at) }}</td><td><a href="{{ route('admin.tenant', $l->tenant_id) }}">{{ $l->name }}</a></td><td>{{ $l->provider }}</td><td>{{ $l->event }}</td><td class="ltr small">{{ $l->code }}</td></tr>@empty<tr><td class="muted">لا يوجد.</td></tr>@endforelse</table></div>
@endsection
