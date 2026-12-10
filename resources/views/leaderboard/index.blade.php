@extends('layouts.app')
@section('title', 'Bảng xếp hạng')
@section('content')
<section class="page-hero shell leaderboard-hero"><span class="eyebrow">AI ĐANG DẪN ĐẦU?</span><h1>Bảng xếp hạng</h1><p>Điểm số tích lũy qua các mini-game của cộng đồng PartyVerse.</p></section>
<section class="shell leaderboard-layout"><div class="leaderboard-top-three">@foreach ($players->take(3) as $player)<article class="podium-card podium-{{ $loop->iteration }}"><span class="podium-place">0{{ $loop->iteration }}</span><div class="avatar avatar-large">{{ mb_strtoupper(mb_substr($player->name, 0, 1)) }}</div><strong>{{ $player->name }}</strong><small>Cấp {{ $player->level }}</small><b>{{ number_format($player->total_score) }} <small>điểm</small></b></article>@endforeach</div>
    <div class="panel-card leaderboard-table-wrap"><div class="leaderboard-table-head"><span>HẠNG</span><span>NGƯỜI CHƠI</span><span>CẤP ĐỘ</span><span>CHIẾN THẮNG</span><span>TỔNG ĐIỂM</span></div>@foreach ($players as $player)<div class="leaderboard-row"><strong class="rank-number">{{ str_pad((string) ($players->firstItem() + $loop->index), 2, '0', STR_PAD_LEFT) }}</strong><div class="leader-user"><span class="avatar avatar-small">{{ mb_strtoupper(mb_substr($player->name, 0, 1)) }}</span><div><strong>{{ $player->name }}</strong><small>@{{ $player->username }}</small></div></div><span>Lv. {{ $player->level }}</span><span>{{ number_format($player->wins) }}</span><b>{{ number_format($player->total_score) }}</b></div>@endforeach<div class="pagination-wrap">{{ $players->links() }}</div></div>
</section>
@endsection
