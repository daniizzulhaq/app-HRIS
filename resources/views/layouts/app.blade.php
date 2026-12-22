@php
use App\Support\Access;
$company = DB::table('company_settings')->first();
$nav = [
 'WORKSPACE'=>[['Dashboard','grid','/',null],['Data karyawan','users','/data/employees','employees'],['Departemen & jabatan','building','/organization','organization'],['Kehadiran','clock','/attendance','attendance'],['Cuti, izin & lembur','calendar','/requests',null]],
 'ADMINISTRASI'=>[['Kontrak karyawan','file','/data/contracts','contracts'],['Dokumen karyawan','folder','/data/documents','documents'],['Surat karyawan','mail','/data/letters','letters'],['Kinerja & KPI','chart','/data/performance','performance'],['Rekrutmen','briefcase','/data/vacancies','recruitment']],
 'PAYROLL & KEPATUHAN'=>[['Payroll & slip gaji','wallet','/payroll','payroll'],['Komponen gaji','wallet','/data/compensations','compensation'],['THR, bonus & potongan','spark','/data/adjustments','compensation'],['Administrasi pemerintah','shield','/data/compliance','compliance'],['Kebijakan payroll','settings','/data/policies','policies']],
 'PERUSAHAAN'=>[['Laporan & analitik','chart','/reports','reports'],['Pengaturan','settings','/data/settings','settings'],['Lokasi absensi','building','/data/locations','settings'],['Akun & hak akses','shield','/data/accounts','accounts'],['Audit log','lock','/audit','audit']],
];
$nav['ADMINISTRASI'][] = ['Arsip laporan legal','shield','/data/legal','legal'];
$nav['ADMINISTRASI'][] = ['Surat teguran & SP','file','/data/warnings','legal'];
$nav['ADMINISTRASI'][] = ['Indikator KPI','chart','/data/indicators','indicators'];
if (auth()->user()->role === 'employee') {
    $nav = ['MENU KARYAWAN' => [
        ['Pengajuan cuti','calendar','/requests',null],
        ['Informasi absensi','clock','/attendance','attendance'],
        ['Penilaian kinerja / KPI','chart','/data/performance','performance'],
    ]];
}
$unread=DB::table('notifications')->where('user_id',auth()->id())->whereNull('read_at')->count();
@endphp
<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><link rel="icon" href="/favicon.svg"><meta name="theme-color" content="#393630"><title>@yield('title','Dashboard') · {{ config('app.name') }}</title>@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="{{ auth()->user()->role === 'employee' ? 'employee-workspace' : '' }}">
<a class="skip-link" href="#main-content">Langsung ke konten</a>
<div class="sidebar-overlay" data-sidebar-close></div>
<aside class="sidebar" id="main-navigation" aria-label="Navigasi utama">
 <a class="brand" href="/" aria-label="{{ config('app.name') }} — Beranda"><span class="brand-logo-tile"><img src="/images/ibl-logo.png" alt="Indonesia Bahari Lestari" width="1536" height="1024"></span><span class="brand-copy"><strong>{{ config('app.name') }}</strong><small>PEOPLE & WORKSPACE</small></span></a>
 <div class="workspace-card"><div class="company-mark"><x-icon name="building" /></div><div><strong>{{ $company->name ?? config('app.company_name') }}</strong><small>Workspace perusahaan</small></div><span class="workspace-status" title="Workspace aktif"></span></div>
 <nav>@foreach($nav as $group=>$links)@php($visible=array_filter($links,fn($link)=>!$link[3]||Access::can($link[3])))@if(count($visible))<div class="nav-group"><span class="nav-label">{{ $group }}</span>@foreach($visible as [$label,$icon,$url,$area])<a href="{{ $url }}" class="nav-link {{ ($area==='recruitment'?request()->is('data/vacancies*','data/applicants*','recruitment/*'):($url==='/'?request()->is('/'):request()->is(ltrim($url,'/').'*')))?'active':'' }}" data-nav-label="{{ $label }}"><x-icon :name="$icon" /><span>{{ $label }}</span>@if($url==='/requests' && isset($pending) && $pending)<span class="nav-count">{{ $pending }}</span>@endif</a>@endforeach</div>@endif @endforeach</nav>
 <div class="sidebar-bottom"><div class="support-note"><span class="support-icon"><x-icon name="heart" /></span><div><strong>People make it possible.</strong><p>Ruang kerja untuk tim yang lebih baik.</p></div></div><a href="/profile" class="nav-link"><x-icon name="user" /> Profil saya</a><form method="post" action="/logout">@csrf<button class="nav-link logout"><x-icon name="logout" /> Keluar</button></form><div class="sidebar-version">HUMAN RESOURCE SYSTEM <span>v1.0</span></div></div>
</aside>
<div class="app-shell">
 <header class="topbar"><div class="topbar-left"><button class="icon-button mobile-menu" data-sidebar-toggle aria-label="Buka menu" aria-controls="main-navigation" aria-expanded="false"><x-icon name="menu" /></button><span class="breadcrumb"><x-icon name="building" /> Workspace <span>/</span> <strong>@yield('title','Dashboard')</strong></span></div>
  <div class="topbar-right"><div class="global-search"><x-icon name="search" /><input placeholder="Temukan menu..." aria-label="Cari menu navigasi" data-global-search autocomplete="off"><kbd>Ctrl K</kbd><div class="search-results" data-search-results hidden></div></div><a href="/notifications" class="icon-button notification-button" aria-label="Notifikasi {{ $unread }} belum dibaca"><x-icon name="bell" />@if($unread)<i></i>@endif</a><span class="topbar-divider"></span><a class="user-menu" href="/profile"><span class="avatar purple">{{ collect(explode(' ',auth()->user()->name))->take(2)->map(fn($n)=>mb_substr($n,0,1))->join('') }}</span><span><strong>{{ auth()->user()->name }}</strong><small>{{ Access::ROLES[auth()->user()->role] }}</small></span><x-icon name="chevron" /></a></div>
 </header>
 <main id="main-content">
 @if(session('success'))<div class="alert success" role="status"><x-icon name="check" /><span>{{ session('success') }}</span><button class="icon-button" data-dismiss aria-label="Tutup pemberitahuan"><x-icon name="x" /></button></div>@endif
 @if($errors->any())<div class="alert error" role="alert"><x-icon name="info" /><div><strong>Periksa kembali data Anda.</strong>@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>@endif
 @yield('content')
 </main>
 <footer class="app-footer"><span>© {{ date('Y') }} {{ config('app.name') }}. {{ $company->name ?? config('app.company_name') }}</span><span><x-icon name="shield" /> Data tersimpan dengan aman</span></footer>
</div>
@stack('scripts')
@if(auth()->user()->role === 'employee')
<nav class="employee-bottom-nav" aria-label="Menu karyawan">
 <a href="/requests" class="{{ request()->is('requests*') ? 'active' : '' }}" @if(request()->is('requests*')) aria-current="page" @endif><x-icon name="calendar" /><span>Pengajuan cuti</span></a>
 <a href="/attendance" class="{{ request()->is('attendance*') ? 'active' : '' }}" @if(request()->is('attendance*')) aria-current="page" @endif><x-icon name="clock" /><span>Absensi</span></a>
 <a href="/data/performance" class="{{ request()->is('data/performance*') ? 'active' : '' }}" @if(request()->is('data/performance*')) aria-current="page" @endif><x-icon name="chart" /><span>Kinerja & KPI</span></a>
</nav>
@endif
</body></html>
