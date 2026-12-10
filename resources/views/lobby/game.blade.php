@extends('layouts.app')
@section('title', 'Sảnh '.$game['name'])
@section('content')
<section class="shell game-lobby-hero">
    <a class="back-link" href="{{ route('lobby.index') }}">← Chọn game khác</a>
    <div class="game-lobby-title"><span class="game-index">{{ $game['icon'] }}</span><div><span class="eyebrow">SẢNH RIÊNG CỦA GAME</span><h1>{{ $game['name'] }}</h1><p>{{ $game['description'] }}</p></div></div>
</section>
<section class="shell game-lobby-layout">
    <div class="lobby-main">
        <div class="section-heading compact-heading"><div><span class="eyebrow">PHÒNG CÔNG KHAI</span><h2>Chọn phòng để tham gia</h2></div><span class="count-pill">{{ $rooms->total() }} phòng</span></div>
        @if ($rooms->isNotEmpty())
            <div class="lobby-room-list">
                @foreach ($rooms as $room)
                    <article class="lobby-room-card"><div class="room-game-index">{{ $game['icon'] }}</div><div class="lobby-room-info"><div class="room-status"><i></i> Đang chờ · {{ $room->participants_count }} người</div><h3>{{ $room->name }}</h3><p>Tạo bởi {{ $room->host->name }}</p></div><div class="lobby-room-action"><span class="room-code">{{ $room->room_code }}</span><form method="POST" action="{{ route('rooms.join') }}">@csrf<input type="hidden" name="room_code" value="{{ $room->room_code }}"><button class="button button-primary button-small" type="submit">Vào phòng <span>→</span></button></form></div></article>
                @endforeach
            </div>
            <div class="pagination-wrap">{{ $rooms->links() }}</div>
        @else
            <div class="empty-state"><div class="empty-mark">{{ $game['icon'] }}</div><h3>Chưa có phòng đang chờ</h3><p>Bạn có thể tạo phòng mới hoặc nhập mã bạn bè gửi.</p></div>
        @endif
    </div>
    <aside class="lobby-side">
        <div class="panel-card create-panel" id="create-room"><span class="eyebrow">BẮT ĐẦU MỘT PHÒNG MỚI</span><h2>Tạo phòng {{ $game['name'] }}</h2><p>Mời bạn bè bằng mã phòng sau khi tạo.</p>
            <form method="POST" action="{{ route('rooms.store') }}" class="form-stack" enctype="multipart/form-data">@csrf
                <input type="hidden" name="game_type" value="{{ $gameKey }}">
                <label>Tên phòng<input class="input" name="name" value="{{ old('name', auth()->user()->name.' và hội bạn') }}" required maxlength="80"></label>
                <div class="form-two"><label>Thời gian lượt<select class="input" name="turn_seconds">@foreach ([10,15,20,30,45,60] as $seconds)<option value="{{ $seconds }}" @selected($seconds === 20)>{{ $seconds }} giây</option>@endforeach</select></label><label>Số vòng<select class="input" name="rounds">@foreach ([3,5,7,10,15,20] as $rounds)<option value="{{ $rounds }}" @selected($rounds === 5)>{{ $rounds }} vòng</option>@endforeach</select></label></div>
                @if ($gameKey === 'quick_quiz')
                    <details class="question-builder"><summary>Tự tạo câu hỏi cho nhóm <small>(không bắt buộc)</small></summary><div class="question-builder-fields"><label>Câu hỏi và đáp án<textarea class="input" name="questions_text" rows="5" maxlength="20000" placeholder="Thủ đô của Việt Nam là gì? | Hà Nội&#10;Câu hỏi: 2 + 2 bằng bao nhiêu?&#10;Đáp án: 4">{{ old('questions_text') }}</textarea></label><label>Tải tệp Word (.docx)<input class="input" type="file" name="questions_file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document"></label><small class="muted-copy">Mỗi dòng theo mẫu “Câu hỏi | Đáp án”, hoặc tệp Word có bảng hai cột Câu hỏi và Đáp án. Tối đa 20 câu; để trống để dùng câu hỏi có sẵn.</small></div></details>
                @endif
                <label class="check-row"><input type="checkbox" name="is_private" value="1"> Phòng riêng tư, chỉ vào bằng mã</label>
                <button class="button button-primary button-full" type="submit">Tạo phòng <span>→</span></button>
            </form>
        </div>
        <div class="panel-card join-panel"><span class="eyebrow">ĐÃ CÓ MÃ PHÒNG?</span><h3>Nhập mã để tham gia</h3><form method="POST" action="{{ route('rooms.join') }}" class="join-form">@csrf<input class="input code-input" name="room_code" minlength="6" maxlength="6" required placeholder="A1B2C3" aria-label="Mã phòng"><button class="button button-dark button-small" type="submit">Vào</button></form></div>
    </aside>
</section>
@endsection
