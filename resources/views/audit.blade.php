@extends('layouts.app')
@section('title','Audit log')
@section('content')
<div class="page-heading"><div><div class="eyebrow">SECURITY & TRANSPARENCY</div><h1>Jejak aktivitas sistem</h1><p>Riwayat perubahan, persetujuan, dan akses dokumen.</p></div><span class="stat-icon purple"><x-icon name="lock" /></span></div><section class="panel"><div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Pengguna</th><th>Aktivitas</th><th>Modul</th><th>ID data</th><th>IP</th></tr></thead><tbody>@forelse($rows as $r)<tr><td>{{ \Carbon\Carbon::parse($r->created_at)->format('d M Y H:i:s') }}</td><td>{{ $r->name??'Sistem' }}</td><td class="wrap-cell">{{ $r->action }}</td><td>{{ $r->subject }}</td><td>{{ $r->record_id??'—' }}</td><td>{{ $r->ip??'—' }}</td></tr>@empty<tr><td colspan="6"><x-empty /></td></tr>@endforelse</tbody></table></div><div class="pagination-wrap">{{ $rows->links() }}</div></section>
@endsection
