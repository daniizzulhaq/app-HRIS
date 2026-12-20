@extends('layouts.app')
@section('title','Import kandidat')
@section('content')
<div class="page-heading"><div><div class="eyebrow">REKRUTMEN</div><h1>Import kandidat</h1><p>Tambahkan data kandidat langsung dari spreadsheet Anda.</p></div><a class="button" href="/data/applicants">Kembali ke kandidat</a></div>
<div class="tabs"><a href="/data/vacancies">Lowongan pekerjaan</a><a class="active" href="/data/applicants">Kandidat & interview</a></div>
<section class="panel applicant-import-upload">
    <div><h2>Unggah spreadsheet</h2><p class="muted">Excel (.xlsx, .xls) atau CSV, maksimal 5 MB dan 2.000 kandidat. Bagian dicatat sesuai file; lowongan dan email tidak wajib diisi.</p><a class="text-link" href="{{ route('applicants.template') }}">Unduh template beserta daftar platform</a></div>
    <form method="post" action="{{ route('applicants.import') }}" enctype="multipart/form-data">@csrf
        <label for="candidate-file">File kandidat<input type="file" id="candidate-file" name="file" accept=".xlsx,.xls,.csv" required></label>
        <button type="submit" class="button primary">Lihat pratinjau</button>
    </form>
</section>
@isset($rows)
<section class="panel">
    <div class="panel-heading"><div><h2>Pratinjau import <span class="count-pill">{{ count($rows) }}</span></h2><p class="muted">{{ $errorCount }} baris bermasalah · {{ $duplicates }} kandidat sudah tercatat / duplikat file. Belum ada data disimpan.</p></div></div>
    @if($errorCount)<div class="import-guidance error-text" role="alert">Perbaiki baris bermasalah pada spreadsheet, lalu unggah kembali. Import akan disimpan setelah seluruh baris valid.</div>@endif
    <div class="table-wrap import-preview"><table><thead><tr><th>Baris file</th>@foreach(\App\Services\ApplicantSpreadsheet::HEADERS as $heading)<th>{{ $heading }}</th>@endforeach<th>Pemeriksaan</th></tr></thead><tbody>
    @foreach($rows as $index=>$entry)
        <tr><td>{{ $entry['line'] }}</td>@foreach($spreadsheet->values($entry['data'], $index+1) as $column=>$value)<td>{{ $column===0?($entry['sequence']??$value):$value }}</td>@endforeach<td class="import-check">
            @if($entry['errors'])<span class="field-error">{{ implode(' ', $entry['errors']) }}</span>
            @elseif($entry['duplicate_line'])<span class="muted">Sama dengan baris {{ $entry['duplicate_line'] }}; dilewati.</span>
            @elseif($entry['existing_id'])<span class="muted">Sudah tercatat; dilewati kecuali opsi perbarui dipilih.</span>
            @else<span class="badge green">Siap ditambahkan</span>@endif
        </td></tr>
    @endforeach
    </tbody></table></div>
    <form method="post" action="{{ route('applicants.import.store', $token) }}" class="import-confirm">@csrf
        <label class="import-update-option"><input type="checkbox" name="update_existing" value="1"><span>Perbarui kandidat yang sama<small class="muted">Cocok berdasarkan tanggal panggilan, nama, bagian, telepon, platform, dan nomor akun. Kolom spreadsheet akan diganti; email, dokumen, dan lowongan tetap tersimpan.</small></span></label>
        <div class="heading-actions"><a href="/data/applicants" class="button">Batal</a><button type="submit" class="button primary" @disabled($errorCount>0)>Simpan import</button></div>
    </form>
</section>
@endisset
@endsection
