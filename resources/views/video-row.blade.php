<div class="row" data-id="{{ $v?->id }}" data-pending="{{ $v && !$v->uploaded_at ? '1':'0' }}">
<div class="filename"><span class="film"><svg><use href="#film"/></svg></span><div><b>{{ $v?->name }}</b>
@if($v?->archived_at)<small>В архиве</small>@elseif($v && !$v->uploaded_at)<small>Для продолжения выберите тот же файл</small>@endif
</div></div>
<span class="bytes" title="{{ $v?->size }}">{{ $v?->formattedSize() }}</span>
<span class="time">{{ $v?->uploaded_at?->format('d.m.Y · H:i') ?? 'Не завершено' }}</span>
<div class="controls">
@if(!$v?->archived_at)
@if(!$v || $v->uploaded_at)<button class="icon edit" aria-label="Переименовать" title="Переименовать"><svg><use href="#edit"/></svg></button>@endif
<button class="icon del" aria-label="Удалить" title="Удалить"><svg><use href="#del"/></svg></button>
@endif
</div></div>
