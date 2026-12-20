@extends('layouts.app')
@section('title','Notifikasi')
@section('content')
<div class="page-heading"><div><div class="eyebrow">STAY IN THE LOOP</div><h1>Notifikasi Anda</h1><p>Perkembangan terbaru di workspace perusahaan.</p></div><span class="stat-icon purple"><x-icon name="bell" /></span></div><section class="panel">@forelse($rows as $r)<form method="post" action="/notifications/{{ $r->id }}" class="notification-row {{ !$r->read_at?'unread':'' }}">@csrf<span class="stat-icon {{ $r->read_at?'gray':'purple' }}"><x-icon name="bell" /></span><div><strong>{{ $r->title }}</strong><small>{{ \Carbon\Carbon::parse($r->created_at)->translatedFormat('d F Y, H:i') }}</small></div><button class="button small">Buka</button></form>@empty<x-empty message="Notifikasi akan muncul saat ada aktivitas yang perlu Anda ketahui." />@endforelse<div class="pagination-wrap">{{ $rows->links() }}</div></section>
@endsection
