<?php

namespace App\Support;

use InvalidArgumentException;
use RuntimeException;

class TauriSignature
{
    /**
     * Verify the Tauri CLI's base64-encoded Minisign artifact and signed version.
     *
     * The installer is read in 1 MiB chunks; private signing keys are never needed.
     */
    public function verify(string $installerPath, string $signature, string $publicKey, string $expectedVersion): void
    {
        [$detachedSignature, $verificationKey] = $this->verifyMetadata($signature, $publicKey, $expectedVersion);

        if (! is_file($installerPath) || ! is_readable($installerPath)) {
            throw new InvalidArgumentException('File installer tidak tersedia atau tidak dapat dibaca.');
        }

        $stream = @fopen($installerPath, 'rb');

        if ($stream === false) {
            throw new RuntimeException('File installer gagal dibuka untuk verifikasi.');
        }

        try {
            $hashState = sodium_crypto_generichash_init('', 64);

            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);

                if ($chunk === false) {
                    throw new RuntimeException('File installer gagal dibaca selama verifikasi.');
                }

                sodium_crypto_generichash_update($hashState, $chunk);
            }

            $digest = sodium_crypto_generichash_final($hashState, 64);
        } finally {
            fclose($stream);
        }

        if (! sodium_crypto_sign_verify_detached($detachedSignature, $digest, $verificationKey)) {
            throw new InvalidArgumentException('Signature installer tidak valid. Pastikan file .exe dan .sig berasal dari build yang sama.');
        }
    }

    /** @return array{0: string, 1: string} */
    public function verifyMetadata(string $signature, string $publicKey, string $expectedVersion): array
    {
        if (! extension_loaded('sodium')) {
            throw new RuntimeException('Ekstensi PHP sodium wajib aktif untuk memverifikasi rilis.');
        }

        try {
            $keyLines = $this->decodeEnvelope($publicKey, 4096, 2);
            $keyPacket = $this->decodePacket($keyLines[1], 42);

            if (! in_array(substr($keyPacket, 0, 2), ['Ed', 'ED'], true)) {
                throw new InvalidArgumentException('Algoritme public key tidak didukung.');
            }
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Public key Tauri di server belum valid. Periksa konfigurasi rilis.', previous: $exception);
        }

        $signatureLines = $this->decodeEnvelope($signature, 8192, 4);
        $signaturePacket = $this->decodePacket($signatureLines[1], 74);
        $globalSignature = $this->decodePacket($signatureLines[3], 64);

        if (substr($signaturePacket, 0, 2) !== 'ED') {
            throw new InvalidArgumentException('Signature harus memakai format ED dari Tauri CLI saat ini. Build dan tandatangani ulang installer.');
        }

        if (! hash_equals(substr($keyPacket, 2, 8), substr($signaturePacket, 2, 8))) {
            throw new InvalidArgumentException('Signature dibuat dengan signing key yang berbeda dari public key server.');
        }

        if (! str_starts_with($signatureLines[2], 'trusted comment: ')) {
            throw new InvalidArgumentException('Trusted comment pada signature tidak valid.');
        }

        $trustedComment = substr($signatureLines[2], strlen('trusted comment: '));
        $detachedSignature = substr($signaturePacket, 10, 64);
        $verificationKey = substr($keyPacket, 10, 32);

        if (! sodium_crypto_sign_verify_detached($globalSignature, $detachedSignature.$trustedComment, $verificationKey)) {
            throw new InvalidArgumentException('Signature metadata tidak valid; versi atau signature telah berubah.');
        }

        $signedVersions = array_values(array_filter(
            explode("\t", $trustedComment),
            fn (string $field): bool => str_starts_with($field, 'version:'),
        ));

        if (count($signedVersions) !== 1 || substr($signedVersions[0], 8) !== $expectedVersion) {
            throw new InvalidArgumentException('Versi rilis harus sama dengan versi yang ditandatangani di file .sig.');
        }

        return [$detachedSignature, $verificationKey];
    }

    /**
     * @return list<string>
     */
    private function decodeEnvelope(string $encoded, int $maximumBytes, int $lineCount): array
    {
        if ($encoded === '' || strlen($encoded) > $maximumBytes) {
            throw new InvalidArgumentException('Ukuran atau isi signature tidak valid.');
        }

        $encoded = trim($encoded);

        if (! preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/D', $encoded)) {
            throw new InvalidArgumentException('Gunakan isi file .sig asli dalam format base64 dari Tauri CLI.');
        }

        $decoded = base64_decode($encoded, true);

        if ($decoded === false || base64_encode($decoded) !== $encoded) {
            throw new InvalidArgumentException('Encoding base64 signature tidak valid.');
        }

        $lines = explode("\n", rtrim(str_replace("\r\n", "\n", $decoded), "\n"));

        if (count($lines) !== $lineCount || ! str_starts_with($lines[0], 'untrusted comment: ') || str_contains($decoded, "\0")) {
            throw new InvalidArgumentException('Struktur signature Minisign tidak valid.');
        }

        return $lines;
    }

    private function decodePacket(string $encoded, int $expectedBytes): string
    {
        $decoded = base64_decode($encoded, true);

        if ($decoded === false || strlen($decoded) !== $expectedBytes || base64_encode($decoded) !== $encoded) {
            throw new InvalidArgumentException('Data signature Minisign tidak valid.');
        }

        return $decoded;
    }
}
