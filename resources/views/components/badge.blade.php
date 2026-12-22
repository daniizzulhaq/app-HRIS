@props(['value'])
@php($tone = match((string)$value){'Terverifikasi','Selesai','Aktif','Hadir','Disetujui','Dibayar','Dilaporkan','Diterima','Dibuka','PKWTT'=>'green','Menunggu atasan','Menunggu verifikasi personalia','Menunggu leader','Menunggu verifikasi payroll','Menunggu verifikasi SPV','Menunggu verifikasi HRD','Menunggu persetujuan manajemen','Menunggu','Menunggu persetujuan','Diproses','Interview','PKWT'=>'amber','Ditolak','Alpa','PHK','Pelanggaran'=>'red','Cuti','Izin','Sakit','Prestasi'=>'purple',default=>'gray'})
<span class="badge {{ $tone }}">{{ $value }}</span>
