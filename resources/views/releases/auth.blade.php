@extends('releases.layout')
@section('title', $setup ? 'Buat admin pertama' : 'Login admin')
@section('content')
<section class="card auth-card">
    <span class="eyebrow">OCS CENTRAL</span>
    <h1>{{ $setup ? 'Buat admin pertama' : 'Masuk ke pengelola rilis' }}</h1>
    <p class="muted">{{ $setup ? 'Siapkan akun admin untuk mengunggah dan mempublikasikan pembaruan OCS. Halaman awal ini hanya tersedia di komputer lokal.' : 'Gunakan akun admin untuk mengelola versi dan hasil build aplikasi.' }}</p>
    <form method="post" action="{{ $setup ? route('setup.store') : route('login.store') }}" class="stack">
        @csrf
        @if($setup)<label>Nama<input name="name" value="{{ old('name') }}" required maxlength="100" autocomplete="name" autofocus></label>@endif
        <label>Email<input type="email" name="email" value="{{ old('email') }}" required maxlength="255" autocomplete="username" @if(!$setup) autofocus @endif></label>
        <label>Kata sandi<input type="password" name="password" required @if($setup) minlength="12" maxlength="72" autocomplete="new-password" @else autocomplete="current-password" @endif></label>
        @if($setup)
            <label>Ulangi kata sandi<input type="password" name="password_confirmation" required minlength="12" maxlength="72" autocomplete="new-password"></label>
            <small class="muted">Gunakan minimum 12 karakter dan maksimum 72 byte. Huruf atau simbol non-ASCII dapat memakai lebih dari satu byte. Simpan kata sandi ini untuk login berikutnya.</small>
        @endif
        <button class="button" type="submit">{{ $setup ? 'Buat akun admin' : 'Masuk' }}</button>
    </form>
    @if(!$setup && $canSetup)<p class="auth-link">Belum ada admin? <a href="{{ route('setup') }}">Buat akun pertama</a></p>@endif
</section>
@endsection
