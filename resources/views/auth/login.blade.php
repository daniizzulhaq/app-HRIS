<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="theme-color" content="#393630">
    <link rel="icon" href="/favicon.svg">
    <title>Masuk · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css','resources/js/app.js'])
</head>
<body class="login-page">
    <section class="login-story">
        <a class="login-wordmark" href="/login">{{ config('app.name') }}<span>PEOPLE & WORKSPACE</span></a>
        <div class="story-content">
            <span class="story-tag"><span></span> HUMAN RESOURCE INFORMATION SYSTEM</span>
            <h1>Setiap orang.<br>Setiap proses.<br><em>Lebih terhubung.</em></h1>
            <p>Hadirkan pengalaman kerja yang lebih baik.<br>Satu ruang untuk mengelola dan mengembangkan tim Anda.</p>
            <div class="login-feature-list">
                <span><x-icon name="users" /> Manajemen karyawan</span>
                <span><x-icon name="clock" /> Kehadiran & pengajuan</span>
                <span><x-icon name="wallet" /> Payroll & kinerja</span>
            </div>
        </div>
        <div class="story-footer"><span>PT INDONESIA BAHARI LESTARI</span><span>Built around your people.</span></div>
        <div class="login-architecture" aria-hidden="true"><i></i><i></i><i></i></div>
    </section>
    <section class="login-form-side">
        <div class="login-form">
            <div class="login-company"><img src="/images/ibl-logo.png" alt="Indonesia Bahari Lestari" width="1536" height="1024"></div>
            <span class="login-welcome">SELAMAT DATANG KEMBALI</span>
            <h2>Masuk ke workspace.</h2>
            <p>Kelola hari kerja Anda dengan lebih mudah.</p>
            @if($errors->any())<div class="alert error" role="alert">{{ $errors->first() }}</div>@endif
            <form method="post" action="/login">
                @csrf
                <label for="login-email">Email perusahaan</label>
                <div class="login-input"><x-icon name="mail" /><input id="login-email" type="email" name="email" value="{{ old('email') }}" required autofocus placeholder="nama@perusahaan.com" autocomplete="username"></div>
                <div class="password-label"><label for="login-password">Password</label><span>Akun perusahaan Anda</span></div>
                <div class="login-input"><x-icon name="lock" /><input id="login-password" type="password" name="password" required placeholder="Masukkan password" autocomplete="current-password"><button type="button" class="icon-button password-toggle" data-password-toggle aria-label="Tampilkan password" aria-pressed="false"><x-icon name="eye" /></button></div>
                <label class="checkbox-label"><input type="checkbox" name="remember" value="1"> Ingat saya di perangkat ini</label>
                <button class="button primary wide" type="submit">Masuk ke workspace <x-icon name="arrow-right" /></button>
            </form>
            <div class="login-security"><x-icon name="shield" /><span>Akses aman, sesuai peran Anda.</span></div>
            <p class="login-help">Butuh akses akun? Hubungi administrator HR Anda.</p>
        </div>
        <small class="login-copyright">© {{ date('Y') }} {{ config('app.name') }} · PT Indonesia Bahari Lestari</small>
    </section>
</body>
</html>
