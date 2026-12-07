<?php

namespace App\Services;

use App\Models\DesktopRelease;
use App\Support\TauriSignature;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ResumableReleaseUpload
{
    public const MAX_CHUNK_BYTES = 1048576;

    private const MAX_ACTIVE_UPLOADS = 4;

    private const EXPIRY_SECONDS = 86400;

    public function __construct(private DesktopReleaseStore $store, private TauriSignature $verifier) {}

    public function start(string $owner, string $version, int $size, string $signature, string $notes): array
    {
        return $this->locked(function (string $root) use ($owner, $version, $size, $signature, $notes): array {
            $this->pruneExpired($root);
            try {
                $this->verifier->verifyMetadata($signature, config('ocs.tauri_public_key'), $version);
            } catch (InvalidArgumentException $error) {
                throw ValidationException::withMessages(['signature' => $error->getMessage()]);
            }

            if ($existing = DesktopRelease::query()->where('version', $version)->first()) {
                if ($existing->size !== $size || ! hash_equals($existing->signature, $signature)) {
                    throw ValidationException::withMessages(['version' => 'Versi ini sudah ada dan tidak dapat ditimpa.']);
                }
                $this->store->assertComplete($existing);

                return ['completed' => true, 'version' => $version, 'offset' => $size];
            }

            $active = 0;
            $reserved = 0;
            foreach ($this->uploadDirectories($root) as $dir) {
                $meta = $this->readMetadata($dir);
                if ($meta === null) {
                    continue;
                }
                $offset = $this->offset($dir);
                if ($meta['owner'] === $owner && $meta['version'] === $version
                    && $meta['size'] === $size && hash_equals($meta['signature'], $signature)) {
                    $meta['notes'] = $notes;
                    $meta['touched_at'] = time();
                    $this->writeMetadata($dir, $meta);

                    return $this->progress($dir, $meta);
                }
                $active++;
                $reserved += max(0, 2 * $meta['size'] - $offset);
            }

            if ($active >= self::MAX_ACTIVE_UPLOADS) {
                abort(429, 'Terlalu banyak upload aktif. Selesaikan upload sebelumnya atau tunggu sesi kedaluwarsa.');
            }
            $free = disk_free_space($root);
            if ($free === false || $free < $reserved + 2 * $size + 64 * 1024 * 1024) {
                abort(507, 'Ruang penyimpanan server tidak mencukupi untuk upload dan verifikasi installer.');
            }

            $id = (string) Str::uuid();
            $dir = $root.DIRECTORY_SEPARATOR.$id;
            File::makeDirectory($dir, 0700);
            try {
                $meta = [
                    'owner' => $owner, 'version' => $version, 'size' => $size,
                    'signature' => $signature, 'notes' => $notes, 'touched_at' => time(),
                ];
                $this->writeMetadata($dir, $meta);
            } catch (Throwable $error) {
                File::deleteDirectory($dir);
                throw $error;
            }

            return $this->progress($dir, $meta);
        });
    }

    public function append(string $owner, string $id, int $offset, UploadedFile $chunk): array
    {
        return $this->locked(function (string $root) use ($owner, $id, $offset, $chunk): array {
            [$dir, $meta] = $this->ownedUpload($root, $id, $owner);
            $current = $this->offset($dir);
            if ($offset !== $current) {
                // The prior request may have succeeded even if its response was lost.
                return $this->progress($dir, $meta);
            }

            $bytes = $chunk->getSize();
            if ($bytes < 1 || $bytes > self::MAX_CHUNK_BYTES || $current + $bytes > $meta['size']) {
                throw ValidationException::withMessages(['chunk' => 'Ukuran potongan upload tidak valid.']);
            }
            $meta['touched_at'] = time();
            $this->writeMetadata($dir, $meta);
            $source = fopen($chunk->getRealPath(), 'rb');
            $target = fopen($dir.DIRECTORY_SEPARATOR.'setup.part', 'c+b');
            if ($source === false || $target === false) {
                if (is_resource($source)) {
                    fclose($source);
                }
                if (is_resource($target)) {
                    fclose($target);
                }
                abort(507, 'Potongan upload belum dapat disimpan.');
            }
            try {
                if (fseek($target, $current) !== 0 || stream_copy_to_stream($source, $target) !== $bytes
                    || ! fflush($target) || (function_exists('fsync') && ! fsync($target))) {
                    throw new RuntimeException('Failed to persist upload chunk.');
                }
            } catch (Throwable $error) {
                ftruncate($target, $current);
                fflush($target);
                report($error);
                abort(507, 'Potongan upload belum tersimpan sepenuhnya. Coba lagi.');
            } finally {
                fclose($source);
                fclose($target);
            }

            return $this->progress($dir, $meta);
        });
    }

    public function complete(string $owner, string $id, ?int $userId): array
    {
        return $this->locked(function (string $root) use ($owner, $id, $userId): array {
            [$dir, $meta] = $this->ownedUpload($root, $id, $owner);
            if ($this->offset($dir) !== $meta['size']) {
                abort(409, 'Upload belum lengkap. Lanjutkan potongan yang tersisa.');
            }
            $meta['touched_at'] = time();
            $this->writeMetadata($dir, $meta);
            $signaturePath = $dir.DIRECTORY_SEPARATOR.'setup.exe.sig';
            if (file_put_contents($signaturePath, $meta['signature']."\n") === false) {
                abort(507, 'Signature belum dapat disimpan.');
            }

            try {
                // A lost response or interrupted cleanup must not create duplicate releases.
                $release = DesktopRelease::query()->where('version', $meta['version'])->first();
                if ($release) {
                    if ($release->size !== $meta['size'] || ! hash_equals($release->signature, $meta['signature'])) {
                        throw ValidationException::withMessages(['version' => 'Versi ini sudah ada dan tidak dapat ditimpa.']);
                    }
                    $this->store->assertComplete($release);
                } else {
                    $release = $this->store->store(
                        new UploadedFile($dir.DIRECTORY_SEPARATOR.'setup.part', 'setup.exe', null, UPLOAD_ERR_OK, true),
                        new UploadedFile($signaturePath, 'setup.exe.sig', null, UPLOAD_ERR_OK, true),
                        $meta['version'], $meta['notes'], $userId,
                    );
                }
            } catch (ValidationException $error) {
                if (isset($error->errors()['signature']) || isset($error->errors()['version'])) {
                    File::deleteDirectory($dir);
                }
                throw $error;
            }

            File::deleteDirectory($dir);

            return ['completed' => true, 'version' => $release->version, 'offset' => $release->size];
        });
    }

    public function cancel(string $owner, string $id): void
    {
        $this->locked(function (string $root) use ($owner, $id): void {
            [$dir] = $this->ownedUpload($root, $id, $owner);
            File::deleteDirectory($dir);
        });
    }

    public function prune(): int
    {
        return $this->locked(fn (string $root): int => $this->pruneExpired($root));
    }

    private function locked(Closure $callback): mixed
    {
        $root = $this->store->disk()->path('uploads');
        File::ensureDirectoryExists($root, 0700, true);
        $lock = fopen($root.DIRECTORY_SEPARATOR.'.lock', 'c+b');
        if ($lock === false) {
            abort(507, 'Storage upload server tidak tersedia.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                abort(423, 'Server sedang memproses upload lain. Coba lagi.');
            }

            return $callback($root);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function uploadDirectories(string $root): array
    {
        return array_values(array_filter(File::directories($root), fn (string $dir): bool => Str::isUuid(basename($dir))));
    }

    private function pruneExpired(string $root): int
    {
        $count = 0;
        foreach ($this->uploadDirectories($root) as $dir) {
            $meta = $this->readMetadata($dir);
            $touched = $meta['touched_at'] ?? filemtime($dir);
            if ($touched < time() - self::EXPIRY_SECONDS && File::deleteDirectory($dir)) {
                $count++;
            }
        }

        return $count;
    }

    private function ownedUpload(string $root, string $id, string $owner): array
    {
        abort_unless(Str::isUuid($id), 404);
        $dir = $root.DIRECTORY_SEPARATOR.$id;
        $meta = $this->readMetadata($dir);
        abort_unless($meta !== null && hash_equals($meta['owner'], $owner), 404);
        if ($meta['touched_at'] < time() - self::EXPIRY_SECONDS) {
            File::deleteDirectory($dir);
            abort(410, 'Sesi upload kedaluwarsa. Mulai upload baru.');
        }

        return [$dir, $meta];
    }

    private function readMetadata(string $dir): ?array
    {
        $path = $dir.DIRECTORY_SEPARATOR.'metadata.json';
        if (! is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Failed to read upload metadata.');
        }
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $meta;
    }

    private function writeMetadata(string $dir, array $meta): void
    {
        $path = $dir.DIRECTORY_SEPARATOR.'metadata.json';
        File::replace($path, json_encode($meta, JSON_THROW_ON_ERROR));
    }

    private function offset(string $dir): int
    {
        $path = $dir.DIRECTORY_SEPARATOR.'setup.part';
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return 0;
        }
        $bytes = filesize($path);
        if ($bytes === false) {
            throw new RuntimeException('Failed to read partial upload size.');
        }

        return $bytes;
    }

    private function progress(string $dir, array $meta): array
    {
        return [
            'upload_id' => basename($dir), 'version' => $meta['version'],
            'offset' => $this->offset($dir), 'size' => $meta['size'],
            'chunk_size' => self::MAX_CHUNK_BYTES, 'completed' => false,
        ];
    }
}
