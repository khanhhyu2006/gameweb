<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0f172a">
    <title>@yield('title', 'PartyVerse') · PartyVerse</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/partyverse.css') }}">
    @stack('head')
</head>
<body data-user-id="{{ auth()->id() ?? 0 }}">
    <header class="site-header">
        <a class="brand" href="{{ route('home') }}" aria-label="PartyVerse trang chủ"><span class="brand-mark">PV</span><span>party<span class="brand-accent">verse</span></span></a>
        <nav class="main-nav" aria-label="Điều hướng chính">
            <a href="{{ route('lobby.index') }}" @class(['active' => request()->routeIs('lobby.*')])>Sảnh chơi</a>
            <a href="{{ route('leaderboard.index') }}" @class(['active' => request()->routeIs('leaderboard.*')])>Bảng xếp hạng</a>
        </nav>
        <div class="header-actions">
            @auth
                <a class="user-chip" href="{{ route('profile.show') }}">@if (auth()->user()->avatar_path)<img class="avatar avatar-small" src="{{ asset('storage/'.auth()->user()->avatar_path) }}" alt="">@else<span class="avatar avatar-small">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>@endif<span class="user-chip-name">{{ auth()->user()->name }}</span></a>
                @if (auth()->user()->isAdmin())<a class="icon-link" href="{{ route('admin.index') }}">Quản trị</a>@endif
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="button button-quiet button-small" type="submit">Đăng xuất</button></form>
            @else
                <a class="button button-quiet button-small" href="{{ route('login') }}">Đăng nhập</a><a class="button button-primary button-small" href="{{ route('register') }}">Tạo tài khoản</a>
            @endauth
        </div>
    </header>
    @if (session('status'))<div class="flash-wrap"><div class="flash-success" role="status">{{ session('status') }}</div></div>@endif
    @if ($errors->any())<div class="flash-wrap"><div class="flash-error" role="alert">{{ $errors->first() }}</div></div>@endif
    <main>@yield('content')</main>
    <footer class="site-footer"><a class="brand brand-footer" href="{{ route('home') }}"><span class="brand-mark">PV</span><span>party<span class="brand-accent">verse</span></span></a><p>Chơi cùng nhau, vui hơn mỗi ngày.</p><span>© {{ now()->year }} PartyVerse</span></footer>
    @stack('scripts')
</body>
</html>
