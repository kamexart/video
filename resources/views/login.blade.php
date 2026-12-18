@extends('layout')
@section('title','Вход')
@section('body')
<main class="center"><form class="panel box" method="POST" action="{{ route('login') }}">
@csrf
<img class="art" src="/clips.svg" alt="">
<h1>Вход в видеоархив</h1>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
<label>Логин<input name="login" required autocomplete="username" value="{{ old('login') }}" autofocus></label>
<label>Пароль<input name="password" type="password" required autocomplete="current-password"></label>
<button class="primary wide">Войти</button>
</form></main>
@endsection
