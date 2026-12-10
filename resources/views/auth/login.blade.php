@extends('layouts.app')
@section('title', 'Đăng nhập')
@section('content')
<section class="auth-shell shell"><div class="auth-aside"><span class="eyebrow">RẤT VUI KHI BẠN QUAY LẠI</span><h1>Hội bạn<br>đang chờ.</h1><p>Đăng nhập để vào phòng, giữ điểm số và tiếp tục hành trình trên bảng xếp hạng.</p><div class="auth-score-card"><span>HÔM NAY CÓ GÌ?</span><strong>4 mini-game<br>đang mở</strong><small>Nối từ · Vẽ đoán · Thật giả · Xếp chữ</small></div></div>
    <div class="auth-card"><div class="auth-card-head"><span class="eyebrow">CHÀO MỪNG TRỞ LẠI</span><h2>Đăng nhập</h2><p>Nhập email và mật khẩu của bạn.</p></div>
        <form method="POST" action="{{ route('login.store') }}" class="form-stack">@csrf
            <label>Email<input class="input" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required autofocus placeholder="ban@email.com"></label>
            <label>Mật khẩu<input class="input" type="password" name="password" autocomplete="current-password" required placeholder="••••••••"></label>
            <label class="check-row"><input type="checkbox" name="remember" value="1"> Giữ mình luôn đăng nhập</label>
            <button class="button button-primary button-full button-large" type="submit">Vào PartyVerse <span>→</span></button>
        </form>
        <p class="auth-switch">Chưa có tài khoản? <a href="{{ route('register') }}">Tạo tài khoản</a></p>
    </div></section>
@endsection
