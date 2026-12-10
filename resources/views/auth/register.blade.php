@extends('layouts.app')
@section('title', 'Tạo tài khoản')
@section('content')
<section class="auth-shell shell"><div class="auth-aside"><span class="eyebrow">LẬP ĐỘI CỦA BẠN</span><h1>Trận vui<br>bắt đầu từ đây.</h1><p>Tạo hồ sơ để giữ thành tích, vào sảnh và mời bạn bè chơi cùng.</p><div class="auth-score-card"><span>HỒ SƠ NGƯỜI CHƠI</span><strong>Mỗi trận<br>thêm một kỷ niệm</strong><small>Điểm · cấp độ · lịch sử chơi</small></div></div>
    <div class="auth-card"><div class="auth-card-head"><span class="eyebrow">BẠN ĐÃ SẴN SÀNG?</span><h2>Tạo tài khoản</h2><p>Chỉ mất một phút để vào sảnh.</p></div>
        <form method="POST" action="{{ route('register.store') }}" class="form-stack">@csrf
            <label>Tên hiển thị<input class="input" name="name" value="{{ old('name') }}" maxlength="60" autocomplete="name" required placeholder="Tên mọi người sẽ thấy"></label>
            <label>Tên người chơi<input class="input" name="username" value="{{ old('username') }}" maxlength="24" autocomplete="username" required placeholder="minh_anh"></label>
            <label>Email<input class="input" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required placeholder="ban@email.com"></label>
            <div class="form-two"><label>Mật khẩu<input class="input" type="password" name="password" minlength="8" autocomplete="new-password" required placeholder="Ít nhất 8 ký tự"></label><label>Nhập lại mật khẩu<input class="input" type="password" name="password_confirmation" minlength="8" autocomplete="new-password" required placeholder="Nhập lần nữa"></label></div>
            <button class="button button-primary button-full button-large" type="submit">Tạo tài khoản <span>→</span></button>
        </form>
        <p class="auth-switch">Đã có tài khoản? <a href="{{ route('login') }}">Đăng nhập</a></p>
    </div></section>
@endsection
