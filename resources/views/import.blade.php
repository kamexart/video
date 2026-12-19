@extends('layout')
@section('title','Импорт площадок')
@section('body')
<main class="center"><form method="post" class="panel box" enctype="multipart/form-data">
@csrf
<h1>Импорт площадок</h1>
<p>В первой строке укажите заголовки «Логин», «Пароль» и «Площадка». В логине допускаются латинские буквы, цифры и подчёркивание. Для логина и пароля используйте текстовый формат ячеек. Минимальная длина пароля — 8 символов.</p>
<p>Подойдёт первый лист XLSX или CSV в UTF-8. До 1000 строк и 2 МБ. Если логин занят, весь импорт отменится.</p>
<p><a href="{{route('excel','sites')}}" download>Скачать образец Excel</a> · <a href="/example.csv" download>Шаблон CSV</a></p>
<label>Файл с площадками<input type="file" name="file" required accept=".csv,.xlsx"></label>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
<button class="primary wide">Загрузить площадки</button>
<a class="secondary wide" href="/admin/users">К списку площадок</a>
</form></main>
@endsection
