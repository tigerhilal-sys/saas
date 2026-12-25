<div @class(['board', 'kitchen' => $kitchen ?? false])>
@foreach ($statuses as $status)
  <section class="column">
    <h3>{{ STATUS_AR[$status] }} <span class="badge">{{ ($groups[$status] ?? collect())->count() }}</span></h3>
    @forelse ($groups[$status] ?? [] as $o)
      <article class="order">
        <div class="row between"><span class="num">{{ $o->number }}</span><span class="small muted">{{ dt($o->received_at, 'H:i') }} · {{ (int) $o->received_at->diffInMinutes(now()) }} د</span></div>
        @if ($q = $qr[$o->id] ?? null)
          @if ($q->contains('claimed', true))<span class="badge connected">📱 الجوال مربوط</span>
          @elseif ($q->contains('open', true))<span class="badge pending">رمز الستاند مفتوح</span>@endif
        @endif
        @if ($o->items)<ul>@foreach ($o->items as $item)<li>{{ $item['qty'] }} × {{ $item['name'] }}</li>@endforeach</ul>@endif
        @if (($n = $notes[$o->id] ?? null) && $o->status === 'called')
          <div class="small muted">@foreach ($n->slice(-2) as $note){{ strtoupper($note->channel) }}: <span class="badge {{ $note->status }}">{{ ['queued'=>'بالانتظار','sent'=>'أُرسل','failed'=>'فشل','skipped'=>'لم يُرسل'][$note->status] }}</span> @endforeach</div>
        @endif
        <div class="row">
          @foreach (['received' => ['preparing' => 'بدء التجهيز'], 'preparing' => ['ready' => 'جاهز'], 'ready' => [], 'called' => ['delivered' => 'تم التسليم']][$o->status] as $to => $label)
            <form method="post" action="{{ route('app.orders.status', $o->id) }}" data-ajax>@csrf<input type="hidden" name="status" value="{{ $to }}"><button class="btn sm {{ $to === 'ready' ? 'ok' : '' }}">{{ $label }}</button></form>
          @endforeach
          @unless ($kitchen ?? false)
            @if ($o->status !== 'received')
              <form method="post" action="{{ route('app.orders.call', $o->id) }}" data-ajax>@csrf<button class="btn blue sm">{{ $o->status === 'called' ? 'إعادة النداء' : '📣 نداء' }}</button></form>
            @endif
            @if ($o->status === 'ready')<form method="post" action="{{ route('app.orders.status', $o->id) }}" data-ajax>@csrf<input type="hidden" name="status" value="delivered"><button class="btn ghost sm">تسليم</button></form>@endif
            <a class="btn ghost sm" href="{{ route('app.orders.show', $o->id) }}">QR</a>
          @endunless
        </div>
      </article>
    @empty
      <p class="small muted center">لا طلبات</p>
    @endforelse
  </section>
@endforeach
</div>
