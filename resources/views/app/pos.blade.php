@extends('layouts.app')
@section('title', 'أنظمة الكاشير')
@section('content')
@php($status = ['pending'=>'بانتظار اختبار ناجح','connected'=>'متصل','error'=>'خطأ','disabled'=>'موقوف','disconnected'=>'مفصول'])
@php($events_ar = ['linked'=>'إنشاء الربط','reconnected'=>'إعادة الربط','connected'=>'أصبح متصلًا','test_ok'=>'اختبار ناجح','error'=>'خطأ','auto_disabled'=>'إيقاف تلقائي','paused'=>'إيقاف','resumed'=>'استئناف','disconnected'=>'فصل الربط','revoke_failed'=>'تعذر إلغاء التفويض','deleted'=>'حذف الاتصال'])
<h1>أنظمة الكاشير</h1>
<p class="muted">تربط حساب الكاشير الخاص بمنشأتك لكل فرع. مفاتيحك تُحفظ مشفرة ولا تُعرض لأحد، ولا يطّلع عليها مالك المنصة.</p>
@unless ($owner)<div class="alert warn">عرض فقط: ربط أنظمة الكاشير وفصلها من صلاحيات مالك المنشأة.</div>@endunless

@if ($connections->isEmpty())<div class="empty">لا يوجد اتصال بعد.</div>@endif
<div class="grid2">@foreach ($connections as $c)
  @php($info = $connectors[$c->provider])
  @php($class = $info['class'])
  @php($usable = $info['enabled'] && $info['in_plan'])
  <div class="card">
    <div class="row between"><h3>{{ $class::label() }}</h3>
      @if (! $usable)<span class="badge disabled">{{ $info['enabled'] ? 'غير متاح في باقتك' : 'متوقف من المنصة' }}</span>
      @else<span class="badge {{ $c->status }}">{{ $status[$c->status] }}</span>@endif</div>
    <p class="small">الفرع: {{ $branches->firstWhere('id', $c->branch_id)?->name ?? '—' }} · آخر مزامنة ناجحة: {{ dt($c->last_success_at) }}</p>
    @if ($c->last_error)<div class="alert error small">{{ $c->last_error }} <span class="muted">({{ dt($c->last_error_at) }})</span></div>@endif
    @if ($c->status !== 'disconnected')
      @if (in_array($c->provider, ['webhook','square']) && ($c->settings['auth'] ?? '') !== 'oauth')<p class="small">عنوان الإشعار:<code class="secret">{{ route('webhooks.pos', $c->public_id) }}</code></p>@endif
      @if ($c->provider === 'custom')<p class="small">عنوان الواجهة:<code class="secret">{{ url('/api/v1/pos/orders') }}</code></p>@endif
    @endif
    @if ($owner)
      @if (($c->settings['auth'] ?? '') === 'oauth' && $c->status !== 'disconnected' && count($c->settings['locations'] ?? []))
        <form class="row" method="post" action="{{ route('app.pos.location', $c->id) }}">@csrf
          <label>موقع المزود<select name="location_id">@foreach ($c->settings['locations'] as $id => $name)<option value="{{ $id }}" @selected(($c->settings['location_id'] ?? '') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
          <button class="btn sm">حفظ الموقع واختباره</button></form>
      @endif
      <div class="row sp">
        @if ($usable && ! in_array($c->status, ['disabled','disconnected']))
          <form method="post" action="{{ route('app.pos.test', $c->id) }}">@csrf<button class="btn sm">اختبار الاتصال</button></form>
        @endif
        @if ($c->status !== 'disconnected')
          <form method="post" action="{{ route('app.pos.toggle', $c->id) }}">@csrf<button class="btn ghost sm">{{ $c->status === 'disabled' ? 'استئناف' : 'إيقاف مؤقت' }}</button></form>
          <form method="post" action="{{ route('app.pos.disconnect', $c->id) }}" data-confirm="فصل الربط؟ ستُحذف مفاتيحه ويتوقف استقبال الطلبات.">@csrf<button class="btn ghost sm">فصل الربط</button></form>
        @endif
        <form method="post" action="{{ route('app.pos.delete', $c->id) }}" data-confirm="حذف الاتصال؟ تبقى الطلبات السابقة.">@csrf<button class="btn bad sm">حذف</button></form>
      </div>
      @if ($usable)
        <details class="sp"><summary>إعادة الربط</summary>
          @if ($info['oauth'])
            <form method="post" action="{{ route('app.pos.oauth', $c->provider) }}">@csrf<input type="hidden" name="connection" value="{{ $c->id }}"><button class="btn blue sm">إعادة الربط عبر {{ $class::label() }}</button></form>
          @endif
          <form method="post" action="{{ route('app.pos.reconnect', $c->id) }}">@csrf
            @foreach ($class::fields() as $name => $f)
              <div class="field"><label>{{ $f['label'] }}<input class="ltr" type="{{ $f['type'] ?? 'text' }}" name="f[{{ $name }}]" value="{{ ($f['type'] ?? '') === 'password' ? '' : ($c->settings[$name] ?? '') }}" @required($f['required'] ?? false) autocomplete="off"></label></div>
            @endforeach
            <label class="check"><input type="checkbox" name="auto_call" value="1" @checked($c->settings['auto_call'] ?? false)> نداء العميل تلقائيًا عند وصول حالة «جاهز»</label>
            <button class="btn ghost sm sp">{{ $class::fields() ? 'إعادة الربط بمفاتيح جديدة' : 'إعادة الربط وتوليد مفتاح جديد' }}</button>
          </form>
        </details>
      @endif
    @endif
  </div>@endforeach</div>

<h2 class="sp2">الأنظمة المتاحة</h2>
<div class="grid2">@foreach ($connectors as $key => $info)
  @php($class = $info['class'])
  @php($mine = $connections->where('provider', $key))
  <div class="card">
    <div class="row between"><h3>{{ $class::label() }}</h3>
      @if (! $info['available'])<span class="badge pending">بانتظار المزود</span>
      @elseif (! $info['enabled'])<span class="badge disabled">غير مفعّل في المنصة</span>
      @elseif (! $info['in_plan'])<span class="badge pending">غير متاح في باقتك</span>
      @else<span class="badge active">متاح للربط</span>@endif</div>
    <p class="small">حالة التكامل: <b>{{ $mine->isEmpty() ? 'غير مربوط' : $mine->map(fn ($c) => $status[$c->status])->unique()->implode('، ') }}</b>
      @if ($info['available'])<br>طريقة المصادقة: {{ $class::auth() }}@endif</p>
    <p class="small muted">{{ $class::notes() }}</p>
    @if ($owner && $info['enabled'] && $info['in_plan'])
      <details @if (old('provider', $selected) === $key) open @endif><summary>ربط</summary>
        @if ($info['oauth'])
          <form method="post" action="{{ route('app.pos.oauth', $key) }}">@csrf
            <div class="field"><label>الفرع<select name="branch">@foreach ($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select></label></div>
            <label class="check"><input type="checkbox" name="auto_call" value="1"> نداء العميل تلقائيًا عند وصول حالة «جاهز»</label>
            <button class="btn blue sm sp">الربط عبر {{ $class::label() }} (OAuth)</button>
          </form>
          <p class="small muted sp">أو يدويًا بمفاتيح حسابك:</p>
        @endif
        <form method="post" action="{{ route('app.pos') }}">@csrf<input type="hidden" name="provider" value="{{ $key }}">
          <div class="field"><label>الفرع<select name="branch">@foreach ($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select></label></div>
          @foreach ($class::fields() as $name => $f)
            <div class="field"><label>{{ $f['label'] }}<input class="ltr" type="{{ $f['type'] ?? 'text' }}" name="f[{{ $name }}]" @required($f['required'] ?? false) autocomplete="off"></label></div>
          @endforeach
          <label class="check"><input type="checkbox" name="auto_call" value="1"> نداء العميل تلقائيًا عند وصول حالة «جاهز»</label>
          <button class="btn blue sm sp">إنشاء الاتصال</button>
        </form>
      </details>
    @endif
  </div>@endforeach</div>

@if ($logs->count())<h2 class="sp2">سجل الاتصال</h2><div class="card table"><table>
  <tr><th>الوقت</th><th>النظام</th><th>الفرع</th><th>الحدث</th><th>التفاصيل</th></tr>
  @foreach ($logs as $l)<tr><td>{{ dt($l->created_at) }}</td><td>{{ isset($connectors[$l->provider]) ? $connectors[$l->provider]['class']::label() : $l->provider }}</td><td>{{ $branches->firstWhere('id', $l->branch_id)?->name ?? '—' }}</td><td>{{ $events_ar[$l->event] ?? $l->event }}</td><td class="small">{{ $l->message }}</td></tr>@endforeach
</table></div>@endif
@if ($events->count())<h2 class="sp2">آخر الإشعارات الواردة</h2><div class="card table"><table>@foreach ($events as $e)<tr><td>{{ dt($e->created_at) }}</td><td><span class="badge {{ $e->status }}">{{ $e->status }}</span></td><td class="small">{{ $e->error }}</td></tr>@endforeach</table></div>@endif
@endsection
