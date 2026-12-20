@extends('pdf.base')
@section('content')
<h1>{{ $title }}</h1><p>Periode {{ $d['from'] }} – {{ $d['to'] }} · {{ $rows->count() }} baris</p><table><thead><tr>@foreach($headers as $h)<th>{{ $h }}</th>@endforeach</tr></thead><tbody>@forelse($rows as $row)<tr>@foreach($row as $value)<td>{{ is_float($value)?number_format($value,0,',','.'):$value }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($headers) }}">Tidak ada data pada periode ini.</td></tr>@endforelse</tbody></table>
@endsection
