<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title') · Видеоархив</title>
<link rel="stylesheet" href="/portal.css">
<link rel="icon" href="/mark.svg">
</head>
<body>
<svg xmlns="http://www.w3.org/2000/svg" style="display:none" aria-hidden="true"><defs>
<symbol id="plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol>
<symbol id="cal" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-14 4h2m3 0h2m-7 3h2"/></symbol>
<symbol id="exit" viewBox="0 0 24 24"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-13 5 5-5 5m5-5H9"/></symbol>
<symbol id="up" viewBox="0 0 24 24"><path d="M12 16V3m-5 5 5-5 5 5M4 14v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/></symbol>
<symbol id="film" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="m10 9 5 3-5 3z"/></symbol>
<symbol id="edit" viewBox="0 0 24 24"><path d="m4 16 12-12a3 3 0 0 1 4 4L8 20l-5 1zM14 6l4 4"/></symbol>
<symbol id="del" viewBox="0 0 24 24"><path d="M3 6h18M8 6V3h8v3M5 6l1 15h12l1-15m-9 5v5m4-5v5"/></symbol>
<symbol id="close" viewBox="0 0 24 24"><path d="m6 6 12 12M6 18 18 6"/></symbol>
</defs></svg>
<header><div class="bar"><a class="brand" href="/"><img alt="" src="/mark.svg" width="36" height="36">Видеоархив</a>
@auth
<div class="person"><span class="avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name,0,1)) }}</span><div><b>{{ auth()->user()->name }}</b><small>{{ auth()->user()->login }}</small></div></div>
<form method="POST" action="{{ route('logout') }}">@csrf<button class="icon" aria-label="Выйти" title="Выйти"><svg><use href="#exit"/></svg></button></form>
@else<span class="muted">Видеозаписи олимпиад</span>@endauth
</div></header>
@yield('body')
</body>
</html>
