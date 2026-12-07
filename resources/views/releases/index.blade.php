@extends('releases.layout')
@section('title', 'Rilis aplikasi')
@section('content')
<div class="page-heading"><div><span class="eyebrow">DISTRIBUSI APLIKASI</span><h1>Rilis aplikasi OCS</h1><p class="muted">Unggah hasil build, periksa berkas, lalu publikasikan agar tersedia di aplikasi desktop.</p></div><span class="platform">Windows · x64</span></div>
@if(!$signingReady)<div class="notice warning" role="alert">Verifikasi belum siap. Konfigurasikan public key Tauri yang sama dengan aplikasi dan aktifkan ekstensi PHP sodium sebelum upload.</div>@endif
@if($urlError)<div class="notice warning" role="alert">{{ $urlError }}</div>@endif
<div class="release-grid">
    <section class="card upload-card">
        <h2>Upload build baru</h2>
        <p class="muted">Gunakan pasangan installer dan signature dari satu hasil build.</p>
        <form id="release-upload" action="{{ route('releases.store') }}" method="post" enctype="multipart/form-data" class="stack" data-success-url="{{ route('releases.index') }}" data-upload-url="{{ route('releases.uploads.start') }}">
            @csrf
            <label>Versi aplikasi<input name="version" value="{{ old('version') }}" placeholder="1.0.3" required pattern="(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})" maxlength="32"><small>Harus sama dengan versi yang ditandatangani saat build.</small></label>
            <label>Installer (.exe)<input type="file" name="installer" accept=".exe" required><small>Maksimum 1 GiB. Dikirim bertahap; pilih file yang sama untuk melanjutkan upload.</small></label>
            <label>Signature (.sig)<input type="file" name="signature" accept=".sig" required><small>Pilih file .exe.sig yang menyertai installer.</small></label>
            <label>Catatan pembaruan<textarea name="notes" rows="4" maxlength="10000" placeholder="Apa yang berubah pada versi ini?">{{ old('notes') }}</textarea><small>Catatan ini ditampilkan pada pop-up pembaruan di OCS.</small></label>
            <div id="upload-errors" class="notice error" role="alert" hidden></div>
            <div id="upload-status" class="upload-status" role="status" aria-live="polite" hidden><progress id="upload-progress" max="100" value="0"></progress><span id="upload-label">Mengunggah…</span></div>
            <button class="button" type="submit" @disabled(!$signingReady)>Upload sebagai draft</button>
            <button id="upload-cancel" class="button secondary" type="button" hidden disabled style="display:none">Hapus progress upload</button>
        </form>
        <div class="help-note">Draft belum ditawarkan ke pengguna. Setelah berkas terverifikasi, gunakan tombol <strong>Publikasikan</strong>.</div>
    </section>
    <section class="card release-list">
        <div class="section-heading"><h2>Daftar versi</h2><span class="count">{{ $releases->total() }} rilis</span></div>
        @forelse($releases as $release)
            <article class="release-item">
                <div class="release-top"><div><strong class="version">v{{ $release->version }}</strong><span class="badge {{ $release->status }}">{{ ['draft' => 'Draft', 'published' => 'Dipublikasikan', 'withdrawn' => 'Ditarik'][$release->status] ?? $release->status }}</span></div><span class="muted size">{{ number_format($release->size / 1048576, 1, ',', '.') }} MiB</span></div>
                <p class="release-date">Diunggah {{ $release->created_at->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB @if($release->published_at) · Publikasi {{ $release->published_at->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB @endif</p>
                @if($release->notes)<p class="release-notes">{{ $release->notes }}</p>@endif
                @if($release->status === 'published' && $updaterUrl)
                    <label class="url-label">URL download installer<div class="copy-row"><input id="download-{{ $release->id }}" readonly value="{{ $release->downloadUrl() }}" aria-label="URL download versi {{ $release->version }}"><button type="button" class="button secondary compact" data-copy="download-{{ $release->id }}">Salin</button></div></label>
                @elseif($release->status === 'published')
                    <p class="muted small">URL download publik belum tersedia. Perbaiki konfigurasi APP_URL.</p>
                @else
                    <p class="muted small">{{ $release->status === 'draft' ? 'Download publik aktif setelah versi ini dipublikasikan.' : 'Versi ini tidak tersedia pada API pembaruan dan download publik.' }}</p>
                @endif
                <div class="release-actions">
                    <a class="button secondary compact" href="{{ route('releases.download', $release) }}">Download .exe</a>
                    <a class="text-link" href="{{ route('releases.signature', $release) }}">Signature .sig</a>
                    @if($release->status !== 'published')
                        <form method="post" action="{{ route('releases.publish', $release) }}" data-confirm="Publikasikan versi {{ $release->version }} agar ditawarkan ke aplikasi OCS?">@csrf<button type="submit" class="button compact" @disabled(!$updaterUrl)>Publikasikan</button></form>
                    @else
                        <form method="post" action="{{ route('releases.withdraw', $release) }}" data-confirm="Tarik versi {{ $release->version }} dari API dan download publik? Aplikasi yang sudah diperbarui tidak akan diturunkan versinya.">@csrf<button type="submit" class="button danger compact">Tarik rilis</button></form>
                    @endif
                </div>
                <details><summary>Detail integritas</summary><p class="small muted">SHA-256</p><code class="checksum">{{ $release->sha256 }}</code><p class="small muted">Signature dan versi telah diverifikasi ketika diunggah; diverifikasi kembali sebelum publikasi.</p></details>
            </article>
        @empty
            <div class="empty"><div class="empty-icon">↑</div><h3>Belum ada rilis</h3><p>Upload installer hasil build lokal beserta signature untuk memulai.</p></div>
        @endforelse
        @if($releases->hasPages())<nav class="pagination" aria-label="Halaman rilis">@if($releases->previousPageUrl())<a href="{{ $releases->previousPageUrl() }}">← Sebelumnya</a>@endif<span>{{ $releases->currentPage() }} / {{ $releases->lastPage() }}</span>@if($releases->nextPageUrl())<a href="{{ $releases->nextPageUrl() }}">Berikutnya →</a>@endif</nav>@endif
    </section>
</div>
<section class="card endpoint-card"><h2>Endpoint pembaruan Tauri</h2>
@if($updaterUrl)
<p class="muted">Gunakan URL ini pada konfigurasi build desktop. Tauri mengisi versi yang terpasang secara otomatis.</p><div class="copy-row"><input id="updater-endpoint" value="{{ $updaterUrl }}" readonly aria-label="Endpoint pembaruan"><button type="button" class="button secondary compact" data-copy="updater-endpoint">Salin</button></div>
@else
<p class="muted">Endpoint belum tersedia karena konfigurasi APP_URL belum valid.</p>
@endif
<p class="small muted">Server hanya menawarkan versi yang sudah dipublikasikan dan lebih baru. Untuk distribusi ke sekolah, gunakan domain HTTPS yang dapat diakses dari komputer pengguna.</p></section>
@endsection
