@extends('layouts.admin')
@section('title', 'Payment Gateway Settings')
@section('content')
<h1>Payment Gateway Settings</h1>
<p class="muted">المفاتيح تُحفظ مشفرة ولا تعود إلى المتصفح. اترك الحقل فارغًا للإبقاء على قيمته.</p>
@if ($addable)<form class="card row" method="post" action="{{ route('admin.gateways') }}">@csrf<select name="driver" aria-label="البوابة">@foreach ($addable as $k => $class)<option value="{{ $k }}">{{ $class::label() }}</option>@endforeach</select><button class="btn">إضافة بوابة</button></form>@endif
@if ($rows->isEmpty())<div class="empty sp">لم تُضف أي بوابة. لن يعمل الدفع قبل إضافة بوابة وتفعيلها.</div>@endif
@foreach ($rows as $g)
  @php($class = $drivers[$g->driver] ?? null)
  @continue(! $class)
  <div class="card sp">
    <div class="row between"><h2>{{ $class::label() }}</h2><span class="row">
      <span class="badge {{ $g->is_enabled ? 'active' : 'disabled' }}">{{ $g->is_enabled ? 'مفعّلة' : 'معطلة' }}</span>@if ($g->is_default)<span class="badge">الافتراضية</span>@endif
      <span class="badge {{ $g->mode === 'production' ? 'grace' : 'pending' }}">{{ $g->mode === 'production' ? 'Production' : 'Sandbox' }}</span>
      <span class="badge {{ $g->connection_ok ? 'active' : ($g->connection_ok === false ? 'failed' : 'pending') }}">{{ $g->connection_ok ? 'الاتصال ناجح' : ($g->connection_ok === false ? 'الاتصال فاشل' : 'لم يُختبر') }}</span></span></div>
    @if ($class::supportsWebhook())
    <p class="small">عنوان Webhook (سجّله في لوحة المزود):<code class="secret">{{ route('webhooks.payment', $g->driver) }}</code></p>
    @else
    <p class="small">لا يلزم Webhook: يتأكد النظام من الدفع بالاستعلام من المزود عند رجوع العميل وكل 5 دقائق. أضف <code>{{ parse_url(config('app.url'), PHP_URL_HOST) }}</code> ضمن نطاقات callback المسموحة لدى المزود.</p>
    @endif
    <table class="small"><tr><th>آخر عملية ناجحة</th><td>{{ dt($g->last_success_at) }}</td><th>آخر Webhook وصل</th><td>{{ dt($g->last_webhook_at) }}</td></tr>
      <tr><th>آخر خطأ</th><td colspan="3">{{ $g->last_error ? dt($g->last_error_at).' — '.$g->last_error : '—' }}</td></tr></table>
    <form method="post" action="{{ route('admin.gateways.save', $g->id) }}">@csrf
      <div class="grid2 sp">@foreach (['sandbox' => 'مفاتيح Sandbox', 'production' => 'مفاتيح Production'] as $mode => $title)
        <fieldset class="card"><legend>{{ $title }}</legend>
          @foreach ($class::fields() as $field => $label)
            @php($saved = $g->{'credentials_'.$mode}[$field] ?? null)
            <div class="field"><label>{{ $label }}<input class="ltr" type="password" name="keys[{{ $mode }}][{{ $field }}]" autocomplete="new-password" placeholder="{{ $saved ? '••••••••'.substr($saved, -4) : 'غير مضبوط' }}"></label></div>
          @endforeach
        </fieldset>@endforeach</div>
      <div class="row sp"><label>الوضع الفعّال<select name="mode"><option value="sandbox" @selected($g->mode === 'sandbox')>Sandbox</option><option value="production" @selected($g->mode === 'production')>Production</option></select></label>
      <label class="check"><input type="checkbox" name="is_enabled" value="1" @checked($g->is_enabled)> مفعّلة</label>
      <label class="check"><input type="checkbox" name="is_default" value="1" @checked($g->is_default)> الافتراضية</label>
      <button class="btn">حفظ</button></div>
    </form>
    <div class="row sp">
      <form method="post" action="{{ route('admin.gateways.test', $g->id) }}">@csrf<button class="btn ghost sm">اختبار الاتصال</button></form>
      @if ($class::supportsWebhook())
      <form method="post" action="{{ route('admin.gateways.test', $g->id) }}">@csrf<input type="hidden" name="kind" value="webhook"><button class="btn ghost sm">اختبار استقبال Webhook</button></form>
      @endif
    </div>
  </div>
@endforeach
@if ($webhooks->count())<div class="card table sp"><h2>آخر الإشعارات</h2><table>@foreach ($webhooks as $w)<tr><td>{{ dt($w->created_at) }}</td><td>{{ $w->gateway }}</td><td class="ltr small">{{ $w->reference ?? '—' }}</td><td>{{ $w->result ?? '—' }}</td></tr>@endforeach</table></div>@endif
@endsection
