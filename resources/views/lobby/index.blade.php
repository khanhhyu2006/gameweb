@extends('layouts.app')
@section('title', 'Sảnh chơi')
@section('content')
<section class="page-hero shell page-hero-inline"><div><span class="eyebrow"><span class="live-dot"></span> {{ number_format($onlineCount) }} NGƯỜI ĐANG Ở SẢNH</span><h1>Sảnh chơi</h1><p>Tạo một phòng mới hoặc nhập mã để nhập hội.</p></div><a class="button button-outline" href="{{ route('leaderboard.index') }}">Xem bảng xếp hạng <span>→</span></a></section>
<section class="shell lobby-game-picker" aria-labelledby="game-picker-title">
    <div class="section-heading compact-heading"><div><span class="eyebrow">CHỌN CÁCH VUI HÔM NAY</span><h2 id="game-picker-title">Bạn muốn chơi game nào?</h2></div></div>
    <div class="game-grid lobby-game-grid">
        @foreach ($games as $key => $game)
            <a class="game-card game-card-{{ $loop->iteration }}" href="{{ route('lobby.game', $key) }}" aria-label="Chọn game {{ $game['name'] }}">
                <span class="game-index">{{ $game['icon'] }}</span>
                <h3>{{ $game['name'] }}</h3>
                <p>{{ $game['description'] }}</p>
                <span class="card-link">Chọn game này <span>→</span></span>
            </a>
        @endforeach
    </div>
</section>
<section class="shell lobby-layout">
    <div class="lobby-main">
        <div class="section-heading compact-heading"><div><span class="eyebrow">PHÒNG CÔNG KHAI</span><h2>Đang chờ người chơi</h2></div><span class="count-pill">{{ $rooms->total() }} phòng</span></div>
        @if ($rooms->isNotEmpty())
            <div class="lobby-room-list">
                @foreach ($rooms as $room)
                    <article class="lobby-room-card"><div class="room-game-index">{{ $games[$room->game_type]['icon'] ?? 'PV' }}</div><div class="lobby-room-info"><div class="room-status"><i></i> Đang chờ · {{ $room->participants_count }} người</div><h3>{{ $room->name }}</h3><p>{{ $games[$room->game_type]['name'] ?? 'Mini-game' }} <span>·</span> Tạo bởi {{ $room->host->name }}</p></div><div class="lobby-room-action"><span class="room-code">{{ $room->room_code }}</span><form method="POST" action="{{ route('rooms.join') }}">@csrf<input type="hidden" name="room_code" value="{{ $room->room_code }}"><button class="button button-primary button-small" type="submit">Vào phòng <span>→</span></button></form></div></article>
                @endforeach
            </div>
            <div class="pagination-wrap">{{ $rooms->links() }}</div>
        @else
            <div class="empty-state"><div class="empty-mark">PV</div><h3>Chưa có phòng nào</h3><p>Tạo phòng đầu tiên rồi gửi mã cho bạn bè.</p></div>
        @endif
    </div>
    <aside class="lobby-side">
        <div class="panel-card create-panel" id="create-room"><span class="eyebrow">BẠN LÀ CHỦ PHÒNG</span><h2>Tạo phòng mới</h2><p>Chọn trò chơi, đặt luật và bắt đầu vui thôi.</p>
            <form method="POST" action="{{ route('rooms.store') }}" class="form-stack">@csrf
                <label>Tên phòng<input class="input" name="name" value="{{ old('name', auth()->user()->name.' và hội bạn') }}" required maxlength="80"></label>
                <label>Mini-game<select class="input" name="game_type">@foreach ($games as $key => $game)<option value="{{ $key }}" @selected(old('game_type') === $key)>{{ $game['name'] }}</option>@endforeach</select></label>
                <div class="form-two"><label>Thời gian lượt<select class="input" name="turn_seconds">@foreach ([10,15,20,30,45,60] as $seconds)<option value="{{ $seconds }}" @selected($seconds === 20)>{{ $seconds }} giây</option>@endforeach</select></label><label>Số vòng<select class="input" name="rounds">@foreach ([3,5,7,10,15,20] as $rounds)<option value="{{ $rounds }}" @selected($rounds === 5)>{{ $rounds }} vòng</option>@endforeach</select></label></div>
                <label class="check-row"><input type="checkbox" name="is_private" value="1"> Phòng riêng tư, chỉ vào bằng mã</label>
                <button class="button button-primary button-full" type="submit">Tạo phòng <span>→</span></button>
            </form>
        </div>
        <div class="panel-card join-panel"><span class="eyebrow">ĐÃ CÓ MÃ PHÒNG?</span><h3>Nhập mã để tham gia</h3><form method="POST" action="{{ route('rooms.join') }}" class="join-form">@csrf<input class="input code-input" name="room_code" minlength="6" maxlength="6" required placeholder="A1B2C3" aria-label="Mã phòng"><button class="button button-dark button-small" type="submit">Vào</button></form></div>
        <div class="lobby-note"><span class="note-icon">i</span><p>Phòng có thể chuyển đổi mini-game mà không cần tạo lại. Hãy rủ bạn bè cùng chơi nhé.</p></div>
    </aside>
</section>
@endsection
