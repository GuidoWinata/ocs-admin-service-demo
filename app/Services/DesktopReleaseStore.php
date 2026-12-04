<?php

namespace App\Services;

use App\Models\DesktopRelease;
use App\Support\ReleaseUrl;
use App\Support\TauriSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class DesktopReleaseStore
{
    public function __construct(private TauriSignature $verifier) {}

    public function disk(): FilesystemAdapter
    {
        return Storage::disk(config('ocs.release_disk'));
    }

    public function store(UploadedFile $installer, UploadedFile $signature, string $version, ?string $notes, ?int $userId): DesktopRelease
    {
        $directory = 'releases/'.Str::uuid();
        $disk = $this->disk();

        try {
            $disk->putFileAs($directory, $installer, 'setup.exe');
            $encodedSignature = trim(file_get_contents($signature->getRealPath()));
            $disk->put($directory.'/setup.exe.sig', $encodedSignature."\n");
            $path = $disk->path($directory.'/setup.exe');
            $this->assertWindowsInstaller($path);
            $this->verifier->verify($path, $encodedSignature, config('ocs.tauri_public_key'), $version);
            [$major, $minor, $patch] = array_map('intval', explode('.', $version));

            return DesktopRelease::create([
                'version' => $version, 'version_major' => $major, 'version_minor' => $minor, 'version_patch' => $patch,
                'notes' => $notes ?? '', 'directory' => $directory, 'signature' => $encodedSignature,
                'sha256' => hash_file('sha256', $path), 'size' => filesize($path),
                'status' => 'draft', 'uploaded_by' => $userId,
            ]);
        } catch (Throwable $error) {
            $disk->deleteDirectory($directory);

            if ($error instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['version' => 'Versi ini sudah ada dan tidak dapat ditimpa.']);
            }
            if ($error instanceof InvalidArgumentException) {
                throw ValidationException::withMessages(['signature' => $error->getMessage()]);
            }
            if ($error instanceof RuntimeException) {
                report($error);
                throw ValidationException::withMessages(['installer' => 'Upload belum disimpan. Periksa public key Tauri, ekstensi sodium, kapasitas, dan izin storage server.']);
            }
            throw $error;
        }
    }

    public function publish(DesktopRelease $release, ?int $userId): void
    {
        try {
            ReleaseUrl::base();
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['release' => $error->getMessage()]);
        }

        DB::transaction(function () use ($release, $userId): void {
            $locked = DesktopRelease::query()->lockForUpdate()->findOrFail($release->id);
            if ($locked->status === 'published') {
                return;
            }

            $newest = DesktopRelease::query()->whereNotNull('published_at')
                ->orderByDesc('version_major')->orderByDesc('version_minor')->orderByDesc('version_patch')->first();
            if ($newest && version_compare($locked->version, $newest->version, '<')) {
                throw ValidationException::withMessages(['release' => 'Rilis lebih baru pernah dipublikasikan. Gunakan nomor versi yang lebih tinggi.']);
            }

            $this->assertComplete($locked);
            $path = $this->disk()->path($locked->directory.'/setup.exe');
            if (! hash_equals($locked->sha256, hash_file('sha256', $path))) {
                throw ValidationException::withMessages(['release' => 'Checksum installer berubah. Rilis diblokir.']);
            }
            try {
                $this->verifier->verify($path, $locked->signature, config('ocs.tauri_public_key'), $locked->version);
            } catch (InvalidArgumentException|RuntimeException $error) {
                report($error);
                throw ValidationException::withMessages(['release' => 'Verifikasi signature gagal. Rilis belum dipublikasikan.']);
            }
            $locked->update(['status' => 'published', 'published_at' => $locked->published_at ?? now(), 'published_by' => $userId]);
        });
    }

    public function assertComplete(DesktopRelease $release): void
    {
        $disk = $this->disk();
        $installer = $release->directory.'/setup.exe';
        $signature = $release->directory.'/setup.exe.sig';
        if (! $disk->exists($installer) || ! $disk->exists($signature)
            || $disk->size($installer) !== $release->size
            || ! hash_equals($release->signature, trim($disk->get($signature)))) {
            throw ValidationException::withMessages(['release' => 'Berkas rilis tidak lengkap atau berubah. Periksa storage server.']);
        }
    }

    private function assertWindowsInstaller(string $path): void
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Installer tidak dapat dibaca.');
        }
        try {
            $header = fread($stream, 64);
            $offset = strlen($header) >= 64 ? unpack('V', substr($header, 60, 4))[1] : 0;
            if (substr($header, 0, 2) !== 'MZ' || $offset < 64 || $offset > 1048576
                || fseek($stream, $offset) !== 0 || fread($stream, 4) !== "PE\0\0") {
                throw new InvalidArgumentException('Berkas .exe bukan executable Windows yang valid.');
            }
        } finally {
            fclose($stream);
        }
    }
}
