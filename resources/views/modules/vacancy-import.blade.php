@extends('layouts.app')
@section('title','Import lowongan')
@section('content')
<div class="page-heading"><div><div class="eyebrow">REKRUTMEN</div><h1>Import lowongan</h1><p>Tambahkan lowongan pekerjaan langsung dari spreadsheet Anda.</p></div><a class="button" href="/data/vacancies">Kembali ke lowongan</a></div>
<div class="tabs"><a class="active" href="/data/vacancies">Lowongan pekerjaan</a><a href="/data/applicants">Kandidat & interview</a></div>
<section class="panel applicant-import-upload">
    <div><h2>Unggah spreadsheet lowongan</h2><p class="muted">Excel (.xlsx, .xls) atau CSV, maksimal 5 MB dan 2.000 lowongan. Departemen dapat diisi dengan nama atau kode. Posisi/jabatan boleh kosong.</p><a class="text-link" href="{{ route('vacancies.template') }}">Unduh template dan daftar departemen/jabatan</a></div>
    <form method="post" action="{{ route('vacancies.import') }}" enctype="multipart/form-data">@csrf
        <label for="vacancy-file">File lowongan<input type="file" id="vacancy-file" name="file" accept=".xlsx,.xls,.csv" required></label>
        <button type="submit" class="button primary">Lihat pratinjau</button>
    </form>
</section>
@isset($rows)
<section class="panel">
    <div class="panel-heading"><div><h2>Pratinjau import <span class="count-pill">{{ count($rows) }}</span></h2><p class="muted">{{ $errorCount }} baris bermasalah · {{ $duplicates }} lowongan sudah tercatat / duplikat file · {{ $newStructureRows }} baris menggunakan departemen/jabatan baru. Belum ada data disimpan.</p></div></div>
    @if($errorCount)<div class="import-guidance error-text" role="alert">Perbaiki baris bermasalah pada spreadsheet, lalu unggah kembali. Seluruh baris harus valid sebelum import disimpan.</div>@endif
    <div class="table-wrap import-preview"><table><thead><tr><th>Baris file</th>@foreach(\App\Services\VacancySpreadsheet::HEADERS as $heading)<th>{{ $heading }}</th>@endforeach<th>Pemeriksaan</th></tr></thead><tbody>
    @foreach($rows as $index=>$entry)
        <tr><td>{{ $entry['line'] }}</td>@foreach($spreadsheet->values($entry['data'],$entry['sequence']??($index+1)) as $column=>$value)<td @if($column===7) class="vacancy-import-description" @endif>{{ $value }}</td>@endforeach<td class="import-check">
            @if($entry['errors'])<span class="field-error">{{ implode(' ',$entry['errors']) }}</span>
            @elseif($entry['duplicate_line'])<span class="muted">Sama dengan baris {{ $entry['duplicate_line'] }}; dilewati.</span>
            @elseif($entry['existing_id'])<span class="muted">Sudah tercatat; dilewati kecuali opsi perbarui dipilih.</span>
            @elseif($entry['missing_department']||$entry['missing_position'])<span class="muted">@if($entry['missing_department'])Departemen baru: {{ $entry['data']['department'] }}. @endif @if($entry['missing_position'])Jabatan baru: {{ $entry['data']['position'] }} pada departemen {{ $entry['data']['department'] }}.@endif Centang pilihan penambahan data baru di bawah.</span>
            @else<span class="badge green">Siap ditambahkan</span>@endif
        </td></tr>
    @endforeach
    </tbody></table></div>
    <form method="post" action="{{ route('vacancies.import.store',$token) }}" class="import-confirm vacancy-import-confirm">@csrf
        <div class="vacancy-import-options">
            @if($newStructureRows)<label class="import-update-option"><input type="checkbox" name="create_structure" value="1" @checked(old('create_structure'))><span>Tambahkan departemen/jabatan baru dari file<small class="muted">Kode departemen dibuat otomatis. Jabatan baru dibuat pada departemen yang tercantum dengan level 1. Data lama tetap digunakan jika cocok.</small></span></label>@endif
            <label class="import-update-option"><input type="checkbox" name="update_existing" value="1" @checked(old('update_existing'))><span>Perbarui lowongan yang sama<small class="muted">Cocok berdasarkan nama, departemen, jabatan, dan batas lamaran. Jumlah kebutuhan, status, dan deskripsi akan diperbarui; ID lowongan serta kandidat terkait tetap tersimpan.</small></span></label>
        </div>
        <div class="heading-actions"><a href="/data/vacancies" class="button">Batal</a><button type="submit" class="button primary" @disabled($errorCount>0)>Simpan import</button></div>
    </form>
</section>
@endisset
@endsection
