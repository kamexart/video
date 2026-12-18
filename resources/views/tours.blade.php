@extends('layout')
@section('title',$tour?->subject->name ?? 'Мои туры')
@section('body')
<main class="workspace">
<aside>
<div class="line"><h2>Мои туры</h2><span class="count">{{ $tours->count() }}</span></div>
<nav>
@foreach($tours as $item)
<a class="tour {{ $tour->is($item) ? 'chosen' : '' }}" href="{{ route('tours.show',$item) }}"><svg><use href="#cal"/></svg><span>{{ $item->subject->name }}<small>{{ $item->held_on->format('d.m.Y') }} · Тур {{ $item->round }}</small></span><span class="count" data-tour="{{ $item->id }}">{{ $item->videos_count }}</span></a>
@endforeach
</nav>
</aside>
<section>
@if($tour)
<div class="heading"><h1>{{ $tour->subject->name }}</h1><span class="date">Тур {{ $tour->round }}</span><span class="date"><svg><use href="#cal"/></svg>{{ $tour->held_on->format('d.m.Y') }}</span></div>
<div class="drop" id="drop" data-url="{{ route('videos.begin',$tour) }}" data-id="{{ $tour->id }}">
<img src="/clips.svg" alt="" class="art">
<h2>Перетащите видео сюда</h2>
<p>Можно выбрать несколько файлов до 20 ГБ каждый</p>
<button id="choose" class="primary"><svg><use href="#up"/></svg>Выбрать видео</button>
<input type="file" multiple hidden id="files" accept="video/*,.mkv,.mts,.m2ts,.ts,.avi,.wmv,.flv">
</div>
<div id="queue" aria-live="polite"></div>
<div class="line sub"><h2>Видеозаписи</h2><span class="count" id="count">{{ $videos->whereNotNull('uploaded_at')->count() }}</span></div>
<div class="panel list">
<div class="row labels"><span>Название</span><span>Размер</span><span>Загружено, МСК</span><span></span></div>
<div id="rows">
@foreach($videos as $video)
@include('video-row',['v'=>$video])
@endforeach
</div>
<div class="empty" @if($videos->isNotEmpty()) hidden @endif>В этом туре пока нет видео</div>
</div>
<template id="row">@include('video-row',['v'=>null])</template>
@else
<div class="panel welcome"><img src="/clips.svg" alt="" width="176"><h1>Пока нет туров</h1><p>Здесь появятся назначенные вам предметы и туры. Если олимпиады нет в списке, обратитесь к организатору.</p></div>
@endif
</section>
</main>

<dialog id="change"><form id="amend"><h2></h2><p></p><input aria-label="Название видео" maxlength="200" required><div role="alert"></div><div class="actions"><button type="button" class="secondary close">Отмена</button><button class="primary" type="submit"></button></div></form></dialog>
<script src="/upload.js" defer></script>
@endsection
