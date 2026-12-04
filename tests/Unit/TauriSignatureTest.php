<?php

use App\Support\TauriSignature;

beforeEach(function (): void {
    $this->installer = tempnam(sys_get_temp_dir(), 'ocs-signature-');
    file_put_contents($this->installer, "MZ\0OCS signed installer fixture");
});

afterEach(function (): void {
    if (is_file($this->installer)) {
        unlink($this->installer);
    }
});

/**
 * @return array{signature: string, publicKey: string}
 */
function tauriSignatureFixture(string $payload, string $comment = "timestamp:1\tfile:setup.exe\tversion:1.2.3", string $algorithm = 'ED'): array
{
    $keyPair = sodium_crypto_sign_keypair();
    $secretKey = sodium_crypto_sign_secretkey($keyPair);
    $keyId = random_bytes(8);
    $publicKey = sodium_crypto_sign_publickey($keyPair);
    $digest = $algorithm === 'ED' ? sodium_crypto_generichash($payload, '', 64) : $payload;
    $signature = sodium_crypto_sign_detached($digest, $secretKey);
    $globalSignature = sodium_crypto_sign_detached($signature.$comment, $secretKey);

    return [
        'signature' => base64_encode(implode("\n", [
            'untrusted comment: unit test ephemeral key',
            base64_encode($algorithm.$keyId.$signature),
            'trusted comment: '.$comment,
            base64_encode($globalSignature),
            '',
        ])),
        'publicKey' => base64_encode(implode("\n", [
            'untrusted comment: unit test ephemeral public key',
            base64_encode('Ed'.$keyId.$publicKey),
            '',
        ])),
    ];
}

test('accepts a valid Tauri signature while streaming multiple file chunks', function (): void {
    $payload = str_repeat('OCS test chunk ', 200000);
    file_put_contents($this->installer, $payload);
    $fixture = tauriSignatureFixture($payload);

    (new TauriSignature)->verify($this->installer, $fixture['signature'], $fixture['publicKey'], '1.2.3');

    expect(true)->toBeTrue();
});

test('rejects a modified installer paired with a valid signature', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));
    file_put_contents($this->installer, 'MZchanged');

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], $fixture['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'Signature installer tidak valid');
});

test('rejects a version that differs from the signed release', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], $fixture['publicKey'], '1.2.4'))
        ->toThrow(InvalidArgumentException::class, 'Versi rilis harus sama');
});

test('rejects changes to the trusted comment even when its claimed version matches', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));
    $signature = base64_encode(str_replace('version:1.2.3', 'version:1.2.4', base64_decode($fixture['signature'])));

    expect(fn () => (new TauriSignature)->verify($this->installer, $signature, $fixture['publicKey'], '1.2.4'))
        ->toThrow(InvalidArgumentException::class, 'Signature metadata tidak valid');
});

test('rejects a changed payload signature or global signature', function (int $lineIndex): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));
    $lines = explode("\n", base64_decode($fixture['signature']));
    $packet = base64_decode($lines[$lineIndex]);
    $packet[strlen($packet) - 1] = chr(ord($packet[strlen($packet) - 1]) ^ 1);
    $lines[$lineIndex] = base64_encode($packet);
    $signature = base64_encode(implode("\n", $lines));

    expect(fn () => (new TauriSignature)->verify($this->installer, $signature, $fixture['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'Signature metadata tidak valid');
})->with([1, 3]);

test('rejects a signature from an unrelated key', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));
    $other = tauriSignatureFixture(file_get_contents($this->installer));

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], $other['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'signing key yang berbeda');
});

test('does not trust a matching key id if the public key was substituted', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));
    $keyLines = explode("\n", base64_decode($fixture['publicKey']));
    $keyPacket = base64_decode($keyLines[1]);
    $keyLines[1] = base64_encode(substr($keyPacket, 0, 10).sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    $publicKey = base64_encode(implode("\n", $keyLines));

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], $publicKey, '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'Signature metadata tidak valid');
});

test('requires exactly one signed version field', function (string $comment): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer), $comment);

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], $fixture['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'Versi rilis harus sama');
})->with([
    'unsigned version' => "timestamp:1\tfile:setup.exe",
    'filename lookalike' => "timestamp:1\tfile:version:1.2.3",
    'duplicate version' => "timestamp:1\tversion:1.2.3\tversion:1.2.4",
]);

test('rejects malformed signatures without trusting their metadata', function (string $signature): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));

    expect(fn () => (new TauriSignature)->verify($this->installer, $signature, $fixture['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => '',
    'invalid base64' => 'this is not a signature!',
    'not an envelope' => base64_encode('invalid'),
    'over size limit' => str_repeat('a', 8193),
]);

test('rejects raw Minisign input because native Tauri expects its base64 envelope', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));

    expect(fn () => (new TauriSignature)->verify($this->installer, base64_decode($fixture['signature']), $fixture['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'format base64');
});

test('fails clearly when the server public key is missing or malformed', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], '', '1.2.3'))
        ->toThrow(RuntimeException::class, 'Public key Tauri di server belum valid');
});

test('rejects legacy Ed mode so large installers cannot exhaust upload worker memory', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer), algorithm: 'Ed');

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], $fixture['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'format ED');
});

test('fails when the staged installer is missing', function (): void {
    $fixture = tauriSignatureFixture(file_get_contents($this->installer));
    unlink($this->installer);

    expect(fn () => (new TauriSignature)->verify($this->installer, $fixture['signature'], $fixture['publicKey'], '1.2.3'))
        ->toThrow(InvalidArgumentException::class, 'File installer tidak tersedia');
});

test('verifies an explicitly supplied real Tauri CLI artifact', function (): void {
    $installer = getenv('OCS_SIGNATURE_TEST_ARTIFACT');
    $publicKeyPath = getenv('OCS_SIGNATURE_TEST_PUBLIC_KEY');
    $version = getenv('OCS_SIGNATURE_TEST_VERSION');

    if (! $installer || ! $publicKeyPath || ! $version) {
        $this->markTestSkipped('Set OCS_SIGNATURE_TEST_ARTIFACT, OCS_SIGNATURE_TEST_PUBLIC_KEY and OCS_SIGNATURE_TEST_VERSION to verify a local build.');
    }

    (new TauriSignature)->verify(
        $installer,
        file_get_contents($installer.'.sig'),
        file_get_contents($publicKeyPath),
        $version,
    );

    expect(memory_get_peak_usage(true))->toBeLessThan(64 * 1024 * 1024);
});
