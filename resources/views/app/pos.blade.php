@extends('layouts.app')
@section('title', 'أنظمة الكاشير')
@section('content')
<h1>HADER POS HUB</h1>
@unless ($allowed)<div class="alert warn">ربط أنظمة الكاشير غير متاح في باقتك. رقِّ الباقة لتفعيله.</div>@endunless
@if ($connections->isEmpty())<div class="empty">لا يوجد اتصال بعد. اختر نظامًا من القائمة أدناه.</div>@endif
<div class="grid2">@foreach ($connections as $c)
  <div class="card">
    <div class="row between"><h3>{{ $connectors[$c->provider]::label() }}</h3><span class="badge {{ $c->status }}">{{ ['pending'=>'بانتظار أول اتصال','connected'=>'متصل','error'=>'خطأ','disabled'=>'معطل'][$c->status] }}</span></div>
    <p class="small">الفرع: {{ $branches->firstWhere('id', $c->branch_id)?->name }} · آخر نجاح: {{ dt($c->last_success_at) }}</p>
    @if ($c->last_error)<div class="alert error small">{{ $c->last_error }}</div>@endif
    @if (in_array($c->provider, ['webhook','square']))<p class="small">عنوان الإشعار:<code class="secret">{{ route('webhooks.pos', $c->public_id) }}</code></p>@endif
    @if ($c->provider === 'custom')<p class="small">عنوان الواجهة:<code class="secret">{{ url('/api/v1/pos/orders') }}</code></p>@endif
    <div class="row">
      <form method="post" action="{{ route('app.pos.test', $c->id) }}">@csrf<button class="btn sm">اختبار الاتصال</button></form>
      <form method="post" action="{{ route('app.pos.toggle', $c->id) }}">@csrf<button class="btn ghost sm">{{ $c->status === 'disabled' ? 'تفعيل' : 'تعطيل' }}</button></form>
      <form method="post" action="{{ route('app.pos.delete', $c->id) }}" data-confirm="حذف الاتصال؟">@csrf<button class="btn bad sm">حذف</button></form>
    </div>
  </div>@endforeach</div>
<h2 class="sp2">الأنظمة</h2>
<div class="grid2">@foreach ($connectors as $key => $class)
  <div class="card">
    <div class="row between"><h3>{{ $class::label() }}</h3><span class="badge {{ $class::AVAILABILITY === 'available' ? 'active' : 'pending' }}">{{ $class::AVAILABILITY === 'available' ? 'متاح للربط' : 'بانتظار المزود' }}</span></div>
    <p class="small muted">{{ $class::notes() }}</p>
    @if ($allowed && $class::AVAILABILITY === 'available')
      <details @if (old('provider', $selected) === $key) open @endif><summary>ربط</summary>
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
@if ($events->count())<h2 class="sp2">آخر الإشعارات الواردة</h2><div class="card table"><table>@foreach ($events as $e)<tr><td>{{ dt($e->created_at) }}</td><td><span class="badge {{ $e->status }}">{{ $e->status }}</span></td><td class="small">{{ $e->error }}</td></tr>@endforeach</table></div>@endif
@endsection
