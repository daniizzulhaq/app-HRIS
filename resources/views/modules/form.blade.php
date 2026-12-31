@extends('layouts.app')
@section('title',($row?'Edit ':'Tambah ').$m['singular'])
@section('content')
<div class="page-heading"><div><div class="eyebrow">{{ strtoupper($m['title']) }}</div><h1>{{ $row?'Perbarui':'Tambah' }} {{ $m['singular'] }}</h1><p>{{ $m['description'] }}</p></div><a class="button" href="/data/{{ $module }}">Kembali ke daftar</a></div>
@if($module==='applicants')<p class="applicant-form-hint muted">Isi Bagian sesuai data Anda. Lowongan dan email boleh kosong. Untuk banyak kandidat sekaligus, <a class="text-link" href="{{ route('applicants.import') }}">import dari spreadsheet</a>.</p>@endif
@if($module==='vacancies')<p class="applicant-form-hint muted">Untuk menambah banyak lowongan sekaligus, <a class="text-link" href="{{ route('vacancies.import') }}">import dari spreadsheet</a>.</p>@endif
@if($module==='employees')<div class="notice"><x-icon name="info" /><div><strong>Data karyawan dan akun dalam satu form</strong><p>SPV HRD dan HRD Payroll dapat menambah data sekaligus membuat akun untuk semua role. Lengkapi bagian Akun login &amp; hak akses di bawah.</p></div></div>@endif
@if($module==='warnings')<div class="notice"><x-icon name="info" /><div><strong>Potongan SP mengikuti nominal dan bulan payroll yang Anda isi</strong><p>Draft belum menambah potongan. Saat surat diterbitkan, potongan SP masuk satu kali ke payroll bulan yang dipilih. Surat teguran tidak memakai potongan gaji.</p></div></div>@endif
<form method="post" action="{{ $row?route('modules.update',[$module,$row->id]):route('modules.store',$module) }}" enctype="multipart/form-data" class="panel form-panel">@csrf @if($row)@method('put')@endif
<div class="form-intro"><span class="stat-icon purple"><x-icon :name="$m['icon']" /></span><div><h2>Informasi {{ $m['singular'] }}</h2><p>Lengkapi data yang diperlukan. Kolom bertanda * wajib diisi.</p></div></div><div class="form-grid">
@foreach($m['fields'] as $key=>$field)
@php($value=old($key,$row?->$key??($key==='leave_quota'?12:($field['type']==='number'?0:''))))
@if($module==='warnings'&&$key==='status'&&!$row&&!session()->hasOldInput())@php($value='Draft')@endif
@if($module==='vacancies'&&in_array($key,['department_id','position_id']))
@include('modules.vacancy-relation')
@else
<label class="{{ in_array($field['type'],['textarea','file'])?'full-width':'' }}" for="field-{{ $key }}">{{ $field['label'] }} @if(str_starts_with($field['rules'],'required')&&(!$row||$field['type']!=='file'))<span class="required">*</span>@endif
@if($field['type']==='textarea')<textarea name="{{ $key }}" id="field-{{ $key }}" rows="{{ in_array($key,['ter_brackets','annual_brackets'])?8:4 }}" {{ str_starts_with($field['rules'],'required')?'required':'' }}>{{ $value }}</textarea>
@elseif(in_array($field['type'],['select','relation']))<select name="{{ $key }}" id="field-{{ $key }}" {{ str_starts_with($field['rules'],'required')?'required':'' }}><option value="">Pilih {{ strtolower($field['label']) }}</option>@foreach($field['type']==='relation'?($lookups[$key]??[]):$field['options'] as $option=>$label)@if($module!=='accounts'||$key!=='role'||!in_array($option,['spv_hrd','owner']))<option value="{{ $option }}" @selected((string)$value===(string)$option)>{{ $label }}</option>@endif @endforeach</select>
@elseif($field['type']==='file')<input type="file" name="{{ $key }}" id="field-{{ $key }}" accept=".pdf,.jpg,.jpeg,.png" @required(!$row&&str_starts_with($field['rules'],'required'))>@if($row?->$key)<small class="muted">Dokumen sudah tersimpan. Unggah untuk menggantinya.</small>@endif
@else<input type="{{ $field['type'] }}" name="{{ $key }}" id="field-{{ $key }}" value="{{ $field['type']==='password'?'':($field['type']==='time'&&$value?substr($value,0,5):($field['type']==='datetime-local'&&$value?\Carbon\Carbon::parse($value)->format('Y-m-d\TH:i'):$value)) }}" @if($field['type']==='number') step="any" min="0" @endif {{ str_starts_with($field['rules'],'required')?'required':'' }} @if($field['type']==='password') autocomplete="new-password" minlength="12" @endif>
@endif @error($key)<small class="field-error">{{ $message }}</small>@enderror @if($module==='applicants'&&$key==='division')<small class="muted">Wajib diisi jika lowongan tidak dipilih.</small>@endif</label>
@endif
@if($module==='letters'&&$key==='body')<div class="full-width"><button type="button" class="button small" data-letter-template><x-icon name="spark" /> Gunakan template surat</button></div>@endif
@if($module==='compliance'&&$key==='type')@include('modules.government-period-fields')@endif
@endforeach
@if($module==='employees')@include('modules.employee-account-fields')@endif
</div><div class="form-footer"><span><x-icon name="lock" /> Perubahan tercatat dalam audit log.</span><div><a class="button" href="/data/{{ $module }}">Batal</a><button class="button primary" type="submit"><x-icon name="check" /> {{ $module==='employees'?'Simpan data & akun':'Simpan data' }}</button></div></div></form>
@if($module==='vacancies')@include('modules.vacancy-structure')@endif
@if($module==='applicants')<script type="application/json" id="applicant-platforms">@json(\App\Support\RecruitmentPlatforms::ACCOUNTS)</script>@endif
@if($module==='compliance')<script type="application/json" id="government-schedule" data-endpoint="{{ route('government.schedule', [], false) }}" data-edit="{{ $row?'true':'false' }}">@json($governmentSchedule, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>@endif
@endsection
