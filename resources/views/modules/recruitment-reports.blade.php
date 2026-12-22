@extends('layouts.app')
@section('title','Laporan recruitment')
@section('content')
@php($canWrite=\App\Support\Access::can('recruitment',true))
<div class="page-heading"><div><div class="eyebrow">REKRUTMEN</div><h1>Laporan recruitment</h1><p>Laporan bulanan per posisi dan media recruitment, dengan susunan sheet REPORT, KEHADIRAN, dan PRODUKSI.</p></div></div>
@include('modules.recruitment-tabs',['active'=>'reports'])
<section class="panel applicant-import-upload">
    <div><h2>Export laporan bulanan</h2><p class="muted">Jika bulan tersebut sudah diimport, file import yang dipakai. Jika belum, laporan dihitung otomatis dari data kandidat.</p></div>
    <form method="get" action="{{ route('recruitment-reports.export') }}">
        <label for="report-month">Bulan laporan<input type="month" id="report-month" name="month" value="{{ now()->format('Y-m') }}" required></label>
        <button type="submit" class="button primary"><x-icon name="download" /> Export laporan</button>
        <button type="submit" class="button" formaction="{{ route('recruitment-reports.template') }}"><x-icon name="download" /> Unduh template kosong</button>
    </form>
</section>
@if($canWrite)
<section class="panel applicant-import-upload">
    <div><h2>Import laporan recruitment</h2><p class="muted">Unggah file Excel dengan susunan seperti template: sheet REPORT wajib, sheet KEHADIRAN dan PRODUKSI boleh ada. Periode dibaca dari tulisan "Periode November 2026"; pilih bulan hanya jika tulisan itu tidak ada atau ingin diganti. Kolom rumus (total dan %) dihitung ulang.</p></div>
    <form method="post" action="{{ route('recruitment-reports.import') }}" enctype="multipart/form-data">@csrf
        <label for="report-file">File laporan<input type="file" id="report-file" name="file" accept=".xlsx,.xls" required></label>
        <label for="report-import-month">Bulan (opsional)<input type="month" id="report-import-month" name="month" value="{{ old('month') }}"></label>
        <button type="submit" class="button primary">Lihat pratinjau</button>
    </form>
</section>
@endif
@isset($preview)
@php($totals=\App\Services\RecruitmentReport::totals($preview['data']))
@php($report=$preview['data']['report'])
<section class="panel">
    <div class="panel-heading"><div><h2>Pratinjau {{ \Carbon\Carbon::parse($preview['period'])->locale('id')->translatedFormat('F Y') }}</h2><p class="muted">{{ $totals['positions'] }} posisi · {{ $totals['applicants'] }} pelamar · {{ $totals['present'] }} hadir · {{ $totals['accepted'] }} diterima · sheet terbaca: {{ implode(', ',$preview['sheets']) }}. Belum ada data disimpan.</p></div></div>
    @if($preview['errors'])<div class="import-guidance error-text" role="alert"><strong>Perbaiki sel berikut lalu unggah kembali:</strong><ul>@foreach(array_slice($preview['errors'],0,30) as $error)<li>{{ $error }}</li>@endforeach</ul>@if(count($preview['errors'])>30)<p>dan {{ count($preview['errors'])-30 }} lainnya.</p>@endif</div>@endif
    <div class="table-wrap import-preview"><table><thead><tr><th>Posisi</th>@foreach($report['channels'] as $channel)<th>{{ $channel }}</th>@endforeach<th>Total</th><th>H</th><th>TH</th><th>Interview Y</th><th>Interview T</th><th>Lanjutan Y</th><th>Lanjutan T</th><th>Diterima Y</th><th>Diterima T</th></tr></thead><tbody>
    @foreach($report['rows'] as $row)<tr><td>{{ $row['position'] }}</td>@foreach($report['channels'] as $channel)<td>{{ $row['channels'][$channel] ?? '' }}</td>@endforeach<td><strong>{{ array_sum($row['channels']) }}</strong></td>@foreach(\App\Services\RecruitmentReport::COUNTS as $key)<td>{{ $row[$key] ?: '' }}</td>@endforeach</tr>@endforeach
    </tbody></table></div>
    @if($preview['data']['production']['rows'])
    <div class="table-wrap import-preview"><table><thead><tr><th>Produksi · media</th><th>Pelamar</th><th>H</th><th>TH</th><th>Diterima Y</th><th>Diterima T</th>@foreach(\App\Services\RecruitmentReport::RESIGN_BUCKETS as $bucket)<th>Resign {{ $bucket }}</th>@endforeach</tr></thead><tbody>
    @foreach($preview['data']['production']['rows'] as $row)<tr><td>{{ $row['channel'] }}</td><td>{{ $row['applicants'] }}</td><td>{{ $row['present'] ?: '' }}</td><td>{{ $row['absent'] ?: '' }}</td><td>{{ $row['accepted'] ?: '' }}</td><td>{{ $row['rejected'] ?: '' }}</td>@foreach(\App\Services\RecruitmentReport::RESIGN_BUCKETS as $bucket)<td>{{ $row['resign'][$bucket] ?? '' }}</td>@endforeach</tr>@endforeach
    </tbody></table></div>
    @endif
    <form method="post" action="{{ route('recruitment-reports.store',$token) }}" class="import-confirm">@csrf
        @if($exists)<label class="import-update-option"><input type="checkbox" name="replace" value="1" required><span>Ganti laporan bulan ini<small class="muted">Laporan {{ \Carbon\Carbon::parse($preview['period'])->locale('id')->translatedFormat('F Y') }} sudah pernah diimport dan akan ditimpa dengan file ini.</small></span></label>@else<span></span>@endif
        <div class="heading-actions"><a href="{{ route('recruitment-reports.index') }}" class="button">Batal</a><button type="submit" class="button primary" @disabled(count($preview['errors'])>0)>Simpan laporan</button></div>
    </form>
</section>
@endisset
<section class="panel">
    <div class="panel-heading"><h2>Laporan yang sudah diimport <span class="count-pill">{{ $reports->count() }}</span></h2></div>
    @if($reports->isEmpty())<x-empty message="Belum ada laporan yang diimport. Export tetap bisa dibuat dari data kandidat." />@else
    <div class="table-wrap"><table><thead><tr><th>Periode</th><th>Posisi</th><th>Pelamar</th><th>Hadir</th><th>Diterima</th><th>File</th><th>Diimport</th><th class="align-right">Tindakan</th></tr></thead><tbody>
    @foreach($reports as $item)
        <tr><td><strong>{{ \Carbon\Carbon::parse($item->period)->locale('id')->translatedFormat('F Y') }}</strong></td><td>{{ $item->totals['positions'] }}</td><td>{{ $item->totals['applicants'] }}</td><td>{{ $item->totals['present'] }}</td><td>{{ $item->totals['accepted'] }}</td><td>{{ $item->file_name ?: '-' }}</td><td>{{ \Carbon\Carbon::parse($item->updated_at)->format('d/m/Y H:i') }}@if($item->imported_by_name)<br><span class="muted">{{ $item->imported_by_name }}</span>@endif</td>
        <td class="align-right"><div class="heading-actions" style="justify-content:flex-end"><a class="button small" href="{{ route('recruitment-reports.export',['month'=>\Carbon\Carbon::parse($item->period)->format('Y-m')]) }}">Export</a>@if($canWrite)<form method="post" action="{{ route('recruitment-reports.destroy',$item->id) }}" data-confirm="Hapus laporan import bulan ini? Export bulan tersebut akan kembali dihitung dari data kandidat.">@csrf @method('delete')<button class="button small danger">Hapus</button></form>@endif</div></td></tr>
    @endforeach
    </tbody></table></div>@endif
</section>
@endsection
