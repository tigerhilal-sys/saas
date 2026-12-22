@if ($branches->count() > 1)
<form method="get"><select name="branch" data-submit aria-label="الفرع">@foreach ($branches as $b)<option value="{{ $b->id }}" @selected($b->id === $branch->id)>{{ $b->name }}</option>@endforeach</select></form>
@else<span class="badge">{{ $branch->name }}</span>@endif
