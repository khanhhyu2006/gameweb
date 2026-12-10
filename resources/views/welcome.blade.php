@extends('layouts.app')

@section('title', 'Trò chơi vui bắt đầu từ đây')

@section('content')
<section class="hero-section shell">
    <div class="hero-copy">
        <div class="eyebrow"><span class="live-dot"></span> SẢNH PARTY ĐANG MỞ</div>
        <h1>Thêm bạn.<br><span>Thêm cuộc vui.</span></h1>
        <p>Gọi hội bạn vào phòng, chọn mini-game và xem ai là người cuối cùng giữ được phong độ.</p>
        <div class="hero-actions">
            @auth<a class="button button-primary button-large" href="{{ route('lobby.index') }}">Vào sảnh chơi <span aria-hidden="true">→</span></a>
            @else<a class="button button-primary button-large" href="{{ route('register') }}">Chơi miễn phí <span aria-hidden="true">→</span></a><a class="button button-outline button-large" href="{{ route('login') }}">Mình đã có tài khoản</a>@endauth
        </div>
        <div class="hero-proof"><div class="avatar-stack"><i>H</i><i>M</i><i>L</i><i>+</i></div><span><strong>{{ number_format($playerCount) }}+</strong> người chơi đã tham gia</span></div>
    </div>
    <div class="hero-art" aria-label="Minh họa trò chơi PartyVerse">
        <div class="art-spark spark-one">✦</div><div class="art-spark spark-two">✳</div><div class="art-orbit orbit-one"></div><div class="art-orbit orbit-two"></div>
        <div class="art-card art-card-back"><div class="art-mini-label">CÂU HỎI NHANH</div><div class="art-question">Cá heo có phải<br>động vật có vú?</div><div class="art-pills"><span>THẬT</span><span>GIẢ</span></div></div>
        <div class="art-card art-card-front"><div class="art-card-top"><span class="art-dot"></span><span>PHÒNG #PV2048</span><b>LIVE</b></div><div class="art-chain">BÀN HỌC <span>→</span> HỌC SINH</div><div class="art-score"><div class="mini-avatar">M</div><div><strong>Minh Anh</strong><small>Đang dẫn đầu</small></div><b>+ 240</b></div><div class="art-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div></div>
        <div class="art-tag tag-top">4 mini-game</div><div class="art-tag tag-bottom">Chơi cùng hội bạn</div>
    </div>
</section>

<section class="stats-strip shell"><div><strong>04</strong><span>mini-game thú vị</span></div><div><strong>∞</strong><span>người chơi mỗi phòng</span></div><div><strong>01</strong><span>mã phòng để vào chơi</span></div></section>

<section class="section shell" id="games">
    <div class="section-heading"><div><span class="eyebrow">CHỌN CÁCH CHƠI</span><h2>Trò nào cũng có chuyện vui</h2></div><p>Thử nhanh một ván hoặc ở lại chơi cả buổi.</p></div>
    <div class="game-grid">
        @foreach ($games as $game)
            <article class="game-card game-card-{{ $loop->index + 1 }}"><span class="game-index">{{ $game['icon'] }}</span><h3>{{ $game['name'] }}</h3><p>{{ $game['description'] }}</p><a href="{{ auth()->check() ? route('lobby.index') : route('register') }}" class="card-link">Khám phá <span>↗</span></a></article>
        @endforeach
    </div>
</section>

<section class="section section-rooms shell">
    <div class="section-heading"><div><span class="eyebrow">ĐANG CHỜ BẠN</span><h2>Phòng công khai</h2></div><a class="text-link" href="{{ auth()->check() ? route('lobby.index') : route('register') }}">Xem tất cả <span>→</span></a></div>
    @if ($publicRooms->isNotEmpty())
        <div class="public-room-grid">@foreach ($publicRooms as $room)<article class="public-room-card"><div class="room-card-top"><span class="room-status"><i></i> Đang chờ</span><span class="room-code">{{ $room->room_code }}</span></div><h3>{{ $room->name }}</h3><p>{{ config('partyverse.games.'.$room->game_type.'.name') }} · {{ $room->participants_count }} người</p><a class="button button-outline button-small" href="{{ auth()->check() ? route('rooms.show', $room) : route('login') }}">Vào phòng</a></article>@endforeach</div>
    @else
        <div class="empty-state compact-empty"><div class="empty-mark">P</div><h3>Sảnh đang yên ắng</h3><p>Tạo phòng đầu tiên và gọi bạn bè vào chơi nhé.</p>@auth<a class="button button-primary" href="{{ route('lobby.index') }}">Tạo phòng</a>@else<a class="button button-primary" href="{{ route('register') }}">Bắt đầu chơi</a>@endauth</div>
    @endif
</section>

<section class="final-cta shell"><div><span class="eyebrow">HỘI BẠN ĐANG ĐỢI</span><h2>Một phòng nhỏ,<br>cả buổi cười to.</h2></div><a class="button button-dark button-large" href="{{ auth()->check() ? route('lobby.index') : route('register') }}">Tạo phòng ngay <span>→</span></a><span class="cta-orbit"></span></section>
@endsection
