@if (session('ok'))<div class="alert ok" role="status">{{ session('ok') }}</div>@endif
@if (session('error'))<div class="alert error" role="alert">{{ session('error') }}</div>@endif
@if ($errors->any())<div class="alert error" role="alert">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
@if ($secrets = session('secrets'))
  @foreach ($secrets as $label => $value)<div class="alert warn"><b>{{ $label }}</b> — انسخه الآن، لن يظهر مرة أخرى.<code class="secret">{{ $value }}</code></div>@endforeach
@endif
