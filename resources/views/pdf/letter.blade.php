@extends('pdf.base')
@section('content')
<h1 style="text-align:center;text-decoration:underline">SURAT {{ strtoupper($row->type) }}</h1><p style="text-align:center">Nomor: {{ $row->number }}</p><p>Perihal: {{ $row->subject }}</p><table><tr><td>Nama</td><td>{{ $employee->name }}</td></tr><tr><td>ID karyawan</td><td>{{ $employee->employee_number }}</td></tr><tr><td>Jabatan / departemen</td><td>{{ $employee->position->name }} / {{ $employee->department->name }}</td></tr></table><div class="body-letter">{{ $body }}</div><div class="signature">{{ \Carbon\Carbon::parse($row->date)->translatedFormat('d F Y') }}<br>Hormat kami,<strong>{{ $row->signer }}</strong></div>
@endsection
