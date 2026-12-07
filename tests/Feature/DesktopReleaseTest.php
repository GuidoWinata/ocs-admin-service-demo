<?php

use App\Models\DesktopRelease;
use App\Models\User;
use App\Services\DesktopReleaseStore;
use App\Services\ResumableReleaseUpload;
use App\Support\ReleaseUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Storage::fake('ocs_releases');
    $pair = sodium_crypto_sign_keypair();
    $this->releaseTestSecret = sodium_crypto_sign_secretkey($pair);
    $this->releaseTestKeyId = random_bytes(8);
    config([
        'app.url' => 'https://central.example.test',
        'ocs.local_guest_access' => false,
        'ocs.demo_mode' => false,
        'ocs.release_disk' => 'ocs_releases',
        'ocs.tauri_public_key' => base64_encode(
            "untrusted comment: ephemeral feature test key\n".
            base64_encode('Ed'.$this->releaseTestKeyId.sodium_crypto_sign_publickey($pair))."\n"
        ),
    ]);
});

function releaseAdminForTest(): User
{
    return User::factory()->create(['is_release_admin' => true]);
}

/**
 * @return array{version: string, notes: string, installer: UploadedFile, signature: UploadedFile}
 */
function centralUploadForTest(object $context, string $version = '1.0.3', ?string $payload = null): array
{
    $payload ??= 'MZ'.str_repeat("\0", 58).pack('V', 64)."PE\0\0".str_repeat("\0", 96).'OCS release '.$version;
    $signature = sodium_crypto_sign_detached(
        sodium_crypto_generichash($payload, '', 64),
        $context->releaseTestSecret,
    );
    $comment = "timestamp:1\tfile:setup.exe\tversion:".$version;
    $encodedSignature = base64_encode(implode("\n", [
        'untrusted comment: ephemeral feature test key',
        base64_encode('ED'.$context->releaseTestKeyId.$signature),
        'trusted comment: '.$comment,
        base64_encode(sodium_crypto_sign_detached($signature.$comment, $context->releaseTestSecret)),
        '',
    ]));

    return [
        'version' => $version,
        'notes' => 'Perbaikan sinkronisasi dan pembaruan OCS.',
        'installer' => UploadedFile::fake()->createWithContent('setup.exe', $payload),
        'signature' => UploadedFile::fake()->createWithContent('setup.exe.sig', $encodedSignature."\n"),
    ];
}

function centralStoreForTest(object $context, string $version = '1.0.3'): DesktopRelease
{
    $data = centralUploadForTest($context, $version);

    return app(DesktopReleaseStore::class)->store(
        $data['installer'], $data['signature'], $version, $data['notes'], null,
    );
}

test('requires login for the release manager and uploads', function (): void {
    $this->get('/releases')->assertRedirect(route('login'));
    $this->post('/releases', centralUploadForTest($this))->assertRedirect(route('login'));

    expect(DesktopRelease::count())->toBe(0)
        ->and(Storage::disk('ocs_releases')->allFiles())->toBe([]);
});

test('forbids ordinary users from managing or downloading draft releases', function (): void {
    $release = DesktopRelease::factory()->create();
    $this->actingAs(User::factory()->create());

    $this->get('/releases')->assertForbidden();
    $this->post('/releases', centralUploadForTest($this))->assertForbidden();
    $this->post(route('releases.publish', $release))->assertForbidden();
    $this->post(route('releases.withdraw', $release))->assertForbidden();
    $this->get(route('releases.download', $release))->assertForbidden();
});

test('uploads a verified draft then publishes exact Tauri metadata and installer bytes', function (): void {
    $admin = releaseAdminForTest();
    $data = centralUploadForTest($this);
    $expectedPayload = file_get_contents($data['installer']->getRealPath());
    $expectedSignature = trim(file_get_contents($data['signature']->getRealPath()));
    $this->actingAs($admin);

    $this->post('/releases', $data)->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    $release = DesktopRelease::sole();
    expect($release->status)->toBe('draft')
        ->and($release->uploaded_by)->toBe($admin->id)
        ->and($release->sha256)->toBe(hash('sha256', $expectedPayload))
        ->and($release->size)->toBe(strlen($expectedPayload));
    Storage::disk('ocs_releases')->assertExists([$release->directory.'/setup.exe', $release->directory.'/setup.exe.sig']);

    $this->get('/api/v1/desktop/windows/x86_64/1.0.2')->assertNoContent();
    $this->get($release->downloadUrl())->assertNotFound();
    $this->get($release->signatureUrl())->assertNotFound();
    $this->get(route('releases.download', $release))->assertDownload('One-Click-School_1.0.3_x64-setup.exe');

    $this->post(route('releases.publish', $release))->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    $release->refresh();
    expect($release->status)->toBe('published')->and($release->published_by)->toBe($admin->id);
    $this->get('/api/v1/desktop/windows/x86_64/1.0.2')
        ->assertOk()
        ->assertJson([
            'version' => '1.0.3',
            'notes' => $data['notes'],
            'signature' => $expectedSignature,
            'url' => 'https://central.example.test/api/v1/desktop/windows/x86_64/artifacts/1.0.3',
        ])
        ->assertJsonStructure(['pub_date'])
        ->assertHeader('Cache-Control', 'no-store, private');

    $download = $this->get($release->downloadUrl())->assertDownload('One-Click-School_1.0.3_x64-setup.exe');
    expect(file_get_contents($download->baseResponse->getFile()->getPathname()))->toBe($expectedPayload);
    $this->get($release->signatureUrl())->assertDownload('One-Click-School_1.0.3_x64-setup.exe.sig');
    $this->get('/releases')->assertOk()->assertSee('1.0.3')->assertSee($release->downloadUrl());
});

test('returns no update for empty catalog or a current or newer desktop version', function (): void {
    $this->get('/api/v1/desktop/windows/x86_64/1.0.0')->assertNoContent();
    $release = centralStoreForTest($this, '1.0.3');
    app(DesktopReleaseStore::class)->publish($release, null);

    $this->get('/api/v1/desktop/windows/x86_64/1.0.3')->assertNoContent();
    $this->get('/api/v1/desktop/windows/x86_64/2.0.0')->assertNoContent();
});

test('selects releases numerically so 1.0.10 supersedes 1.0.9', function (): void {
    $store = app(DesktopReleaseStore::class);
    $store->publish(centralStoreForTest($this, '1.0.9'), null);
    $store->publish(centralStoreForTest($this, '1.0.10'), null);

    $this->get('/api/v1/desktop/windows/x86_64/1.0.0')->assertOk()->assertJsonPath('version', '1.0.10');
    $this->get('/api/v1/desktop/windows/x86_64/1.0.10')->assertNoContent();
});

test('rejects duplicate uploads without replacing the existing artifact', function (): void {
    $this->actingAs(releaseAdminForTest());
    $this->post('/releases', centralUploadForTest($this))->assertSessionHasNoErrors();
    $release = DesktopRelease::sole();
    $files = Storage::disk('ocs_releases')->allFiles();
    $checksum = $release->sha256;

    $this->post('/releases', centralUploadForTest($this))->assertSessionHasErrors('version');

    expect(DesktopRelease::count())->toBe(1)
        ->and(Storage::disk('ocs_releases')->allFiles())->toBe($files)
        ->and(hash_file('sha256', Storage::disk('ocs_releases')->path($release->directory.'/setup.exe')))->toBe($checksum);
});

test('database uniqueness also removes a competing staged duplicate', function (): void {
    $release = centralStoreForTest($this);
    $files = Storage::disk('ocs_releases')->allFiles();

    expect(fn () => centralStoreForTest($this))->toThrow(ValidationException::class);

    expect(DesktopRelease::count())->toBe(1)
        ->and(Storage::disk('ocs_releases')->allFiles())->toBe($files)
        ->and($release->fresh()->status)->toBe('draft');
});

test('rejects modified signed installers and deletes their staged files', function (): void {
    $data = centralUploadForTest($this);
    $payload = file_get_contents($data['installer']->getRealPath()).'tampering';
    $data['installer'] = UploadedFile::fake()->createWithContent('setup.exe', $payload);
    $this->actingAs(releaseAdminForTest())->post('/releases', $data)->assertSessionHasErrors('signature');

    expect(DesktopRelease::count())->toBe(0)->and(Storage::disk('ocs_releases')->allFiles())->toBe([]);
});

test('rejects an uploaded version different from the signed artifact', function (): void {
    $data = centralUploadForTest($this);
    $data['version'] = '1.0.4';
    $this->actingAs(releaseAdminForTest())->post('/releases', $data)->assertSessionHasErrors('signature');

    expect(DesktopRelease::count())->toBe(0)->and(Storage::disk('ocs_releases')->allFiles())->toBe([]);
});

test('rejects non Windows files even with a valid matching signature', function (): void {
    $data = centralUploadForTest($this, payload: 'this is not a Windows executable');
    $this->actingAs(releaseAdminForTest())->post('/releases', $data)->assertSessionHasErrors('signature');

    expect(DesktopRelease::count())->toBe(0)->and(Storage::disk('ocs_releases')->allFiles())->toBe([]);
});

test('requires stable version and both uploaded files before storing artifacts', function (): void {
    $this->actingAs(releaseAdminForTest())->post('/releases', ['version' => '../1.0.4'])
        ->assertSessionHasErrors(['version', 'installer', 'signature']);

    expect(DesktopRelease::count())->toBe(0)->and(Storage::disk('ocs_releases')->allFiles())->toBe([]);
});

test('blocks publication after installer corruption without exposing the draft', function (): void {
    $release = centralStoreForTest($this);
    $path = $release->directory.'/setup.exe';
    $payload = Storage::disk('ocs_releases')->get($path);
    $payload[strlen($payload) - 1] = 'x';
    Storage::disk('ocs_releases')->put($path, $payload);

    $this->actingAs(releaseAdminForTest())->post(route('releases.publish', $release))->assertSessionHasErrors('release');
    expect($release->fresh()->status)->toBe('draft');
    $this->get('/api/v1/desktop/windows/x86_64/1.0.0')->assertNoContent();
});

test('blocks publication when a staged signature is missing', function (): void {
    $release = centralStoreForTest($this);
    Storage::disk('ocs_releases')->delete($release->directory.'/setup.exe.sig');

    $this->actingAs(releaseAdminForTest())->post(route('releases.publish', $release))->assertSessionHasErrors('release');
    expect($release->fresh()->status)->toBe('draft');
});

test('fails closed if a published artifact becomes incomplete', function (): void {
    $release = centralStoreForTest($this);
    app(DesktopReleaseStore::class)->publish($release, null);
    Storage::disk('ocs_releases')->delete($release->directory.'/setup.exe.sig');

    $this->get('/api/v1/desktop/windows/x86_64/1.0.0')->assertStatus(503)->assertJsonMissingPath('url');
    $this->get($release->downloadUrl())->assertStatus(503);
    $this->get($release->signatureUrl())->assertStatus(503);
});

test('withdraws a published release from checks and public downloads', function (): void {
    $release = centralStoreForTest($this);
    app(DesktopReleaseStore::class)->publish($release, null);

    $this->actingAs(releaseAdminForTest())->post(route('releases.withdraw', $release))->assertSessionHasNoErrors();
    expect($release->fresh()->status)->toBe('withdrawn')->and($release->fresh()->published_at)->not->toBeNull();
    $this->get('/api/v1/desktop/windows/x86_64/1.0.0')->assertNoContent();
    $this->get($release->downloadUrl())->assertNotFound();
    $this->get($release->signatureUrl())->assertNotFound();
});

test('does not allow an older release to be published after a newer one was withdrawn', function (): void {
    $older = centralStoreForTest($this, '1.0.3');
    $newer = centralStoreForTest($this, '1.0.4');
    app(DesktopReleaseStore::class)->publish($newer, null);
    $newer->update(['status' => 'withdrawn']);

    $this->actingAs(releaseAdminForTest())->post(route('releases.publish', $older))->assertSessionHasErrors('release');
    expect($older->fresh()->status)->toBe('draft');
});

test('requires HTTPS for production publication', function (): void {
    $release = centralStoreForTest($this);
    $this->actingAs(releaseAdminForTest());
    $this->app->instance('env', 'production');
    config(['app.url' => 'http://central.example.test']);

    $this->withSession(['_token' => 'test-csrf-token'])
        ->post(route('releases.publish', $release), ['_token' => 'test-csrf-token'])
        ->assertSessionHasErrors('release');
    expect($release->fresh()->status)->toBe('draft');
});

test('protects upload and login posts with CSRF middleware', function (): void {
    $this->app->instance('env', 'local');
    $this->post('/login', ['email' => 'admin@example.test', 'password' => 'anything'])->assertStatus(419);
    $this->actingAs(releaseAdminForTest())->post('/releases', centralUploadForTest($this))->assertStatus(419);

    expect(DesktopRelease::count())->toBe(0);
});

test('creates the first administrator only from local loopback setup', function (): void {
    $this->app->instance('env', 'local');
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->get('http://127.0.0.1/setup')->assertOk();
    $this->withSession(['_token' => 'setup-csrf-token'])
        ->post('http://127.0.0.1/setup', [
            '_token' => 'setup-csrf-token',
            'name' => 'OCS Developer',
            'email' => 'developer@example.test',
            'password' => 'test-only-password-123',
            'password_confirmation' => 'test-only-password-123',
        ])->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();

    $admin = User::sole();
    expect($admin->is_release_admin)->toBeTrue()->and(Hash::check('test-only-password-123', $admin->password))->toBeTrue();
    $this->assertAuthenticatedAs($admin);
    Auth::logout();
    $this->get('http://127.0.0.1/setup')->assertNotFound();
});

test('hides first administrator setup outside its local boundary', function (string $environment, string $ip, string $host): void {
    $this->app->instance('env', $environment);
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->get('http://'.$host.'/setup')->assertNotFound();
    $this->withSession(['_token' => 'setup-csrf-token'])
        ->post('http://'.$host.'/setup', ['_token' => 'setup-csrf-token'])
        ->assertNotFound();
    expect(User::count())->toBe(0);
})->with([
    'production' => ['production', '127.0.0.1', '127.0.0.1'],
    'remote client' => ['local', '192.0.2.8', '127.0.0.1'],
    'non local host' => ['local', '127.0.0.1', 'central.example.test'],
]);

test('allows an administrator to login and invalidates authentication on logout', function (): void {
    $admin = User::factory()->create(['is_release_admin' => true, 'password' => 'test-only-password-123']);
    $this->get('/login')->assertOk();
    $this->post('/login', ['email' => $admin->email, 'password' => 'test-only-password-123'])
        ->assertRedirect(route('releases.index'));
    $this->assertAuthenticatedAs($admin);
    $this->post('/logout')->assertRedirect(route('login'));
    $this->assertGuest();
});

test('rejects ordinary user credentials at the admin login', function (): void {
    $user = User::factory()->create(['password' => 'test-only-password-123']);
    $this->post('/login', ['email' => $user->email, 'password' => 'test-only-password-123'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('rejects invalid platform and version paths before they reach the catalog', function (string $path): void {
    $this->get($path)->assertNotFound();
})->with([
    '/api/v1/desktop/linux/x86_64/1.0.0',
    '/api/v1/desktop/windows/x86_64/v1.0.0',
    '/api/v1/desktop/windows/x86_64/01.0.0',
    '/api/v1/desktop/windows/x86_64/artifacts/1.0.0-beta',
]);

test('rejects unsafe release base URLs before publication without leaking their value', function (string $baseUrl): void {
    $release = centralStoreForTest($this);
    config(['app.url' => $baseUrl]);

    expect(fn () => app(DesktopReleaseStore::class)->publish($release, null))
        ->toThrow(ValidationException::class);
    expect($release->fresh()->status)->toBe('draft');

    $this->actingAs(releaseAdminForTest())
        ->get('https://central.example.test/releases')
        ->assertOk()
        ->assertSee('Konfigurasi URL rilis belum valid.')
        ->assertDontSee('release-url-secret')
        ->assertDontSee('id="updater-endpoint"', false);
})->with([
    'credentials' => ['https://release-user:release-url-secret@central.example.test'],
    'query' => ['https://central.example.test?token=release-url-secret'],
    'empty query' => ['https://central.example.test?'],
    'fragment' => ['https://central.example.test#release-url-secret'],
    'empty fragment' => ['https://central.example.test#'],
    'control character' => ["https://central.example.test/\nrelease-url-secret"],
    'missing host' => ['https:///release-url-secret'],
    'non HTTPS remote host' => ['http://central.example.test'],
    'unsupported HTTP loopback alias' => ['http://localhost:8091'],
    'oversized base URL' => ['https://central.example.test/'.str_repeat('p', 2048)],
]);

test('fails closed after a published release URL becomes invalid and keeps the manager usable', function (): void {
    $release = centralStoreForTest($this);
    app(DesktopReleaseStore::class)->publish($release, null);
    config(['app.url' => 'https://release-user:release-url-secret@central.example.test']);

    $this->get('https://central.example.test/api/v1/desktop/windows/x86_64/1.0.2')
        ->assertStatus(503)
        ->assertJsonMissingPath('url')
        ->assertDontSee('release-url-secret')
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->actingAs(releaseAdminForTest())->get('https://central.example.test/releases')
        ->assertOk()
        ->assertSee('Perbaiki konfigurasi APP_URL.')
        ->assertDontSee('release-url-secret')
        ->assertDontSee('id="download-'.$release->id.'"', false);
    expect(fn () => $release->downloadUrl())->toThrow(InvalidArgumentException::class)
        ->and(fn () => $release->signatureUrl())->toThrow(InvalidArgumentException::class);
});

test('preserves a valid HTTPS base path and normalizes its trailing slash', function (): void {
    config(['app.url' => 'https://central.example.test/ocs/']);
    $release = centralStoreForTest($this);
    app(DesktopReleaseStore::class)->publish($release, null);

    expect($release->downloadUrl())->toBe('https://central.example.test/ocs/api/v1/desktop/windows/x86_64/artifacts/1.0.3')
        ->and($release->signatureUrl())->toBe('https://central.example.test/ocs/api/v1/desktop/windows/x86_64/artifacts/1.0.3/signature')
        ->and(ReleaseUrl::updaterEndpoint())->toBe('https://central.example.test/ocs/api/v1/desktop/windows/x86_64/{{current_version}}');
});

test('allows the exact HTTP loopback used by the demo only outside production', function (): void {
    config(['app.url' => 'http://127.0.0.1:8091/']);
    $release = centralStoreForTest($this);
    app(DesktopReleaseStore::class)->publish($release, null);
    expect($release->downloadUrl())->toBe('http://127.0.0.1:8091/api/v1/desktop/windows/x86_64/artifacts/1.0.3');

    $this->app->instance('env', 'production');
    expect(fn () => ReleaseUrl::base())->toThrow(InvalidArgumentException::class);
});

test('rejects oversized setup passwords before hashing and never creates an administrator', function (mixed $password): void {
    $this->app->instance('env', 'local');
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->withSession(['_token' => 'setup-csrf-token'])
        ->post('http://127.0.0.1/setup', [
            '_token' => 'setup-csrf-token',
            'name' => 'Password Boundary Test',
            'email' => 'password-boundary@example.test',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasErrors('password');

    expect(User::count())->toBe(0);
})->with([
    'ASCII above 72 bytes' => [str_repeat('a', 73)],
    'Unicode above 72 bytes' => [str_repeat('é', 37)],
    'non string input' => [['not-a-password-string']],
]);

test('rejects oversized CLI passwords before creating an administrator', function (string $password): void {
    $this->artisan('ocs:admin', ['email' => 'cli-password-boundary@example.test'])
        ->expectsQuestion('Kata sandi baru (minimum 12 karakter, maksimum 72 byte)', $password)
        ->expectsQuestion('Ulangi kata sandi baru', $password)
        ->assertFailed();

    expect(User::count())->toBe(0);
})->with([
    'ASCII above 72 bytes' => [str_repeat('b', 73)],
    'Unicode above 72 bytes' => [str_repeat('é', 37)],
]);

test('accepts setup passwords at the exact 72 byte boundary', function (string $password): void {
    $this->app->instance('env', 'local');
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->withSession(['_token' => 'setup-csrf-token'])
        ->post('http://127.0.0.1/setup', [
            '_token' => 'setup-csrf-token',
            'name' => 'Password Boundary Test',
            'email' => 'password-boundary@example.test',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();

    expect(User::count())->toBe(1)
        ->and(Hash::check($password, User::sole()->password))->toBeTrue();
})->with([
    'ASCII at 72 bytes' => [str_repeat('a', 72)],
    'Unicode at 72 bytes' => [str_repeat('é', 36)],
]);

test('allows localhost guest to open upload page and manage a verified release without an account', function (): void {
    $this->app->instance('env', 'local');
    config(['ocs.local_guest_access' => true, 'app.url' => 'http://127.0.0.1:8091']);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $base = 'http://127.0.0.1:8091';
    $this->get($base.'/')->assertRedirect('/releases');
    $this->get($base.'/releases')->assertOk()
        ->assertSee('Upload build baru')
        ->assertDontSee('Keluar');
    $this->get($base.'/login')->assertRedirect(route('releases.index'));
    $this->get($base.'/setup')->assertRedirect(route('releases.index'));
    $this->withSession(['_token' => 'guest-csrf-token'])
        ->post($base.'/setup', ['_token' => 'guest-csrf-token'])->assertNotFound();
    $this->post($base.'/releases', centralUploadForTest($this))->assertStatus(419);
    $this->post($base.'/releases', [...centralUploadForTest($this), '_token' => 'guest-csrf-token'])
        ->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    $release = DesktopRelease::sole();
    expect($release->status)->toBe('draft')->and($release->uploaded_by)->toBeNull();
    $this->get($base.'/api/v1/desktop/windows/x86_64/1.0.2')->assertNoContent();
    $this->get(route('releases.download', $release))->assertDownload();
    $this->post(route('releases.publish', $release), ['_token' => 'guest-csrf-token'])
        ->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    expect($release->fresh()->status)->toBe('published')->and($release->fresh()->published_by)->toBeNull();
    $this->get($base.'/api/v1/desktop/windows/x86_64/1.0.2')->assertOk()->assertJsonPath('version', '1.0.3');
    $this->post(route('releases.withdraw', $release), ['_token' => 'guest-csrf-token'])
        ->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    expect($release->fresh()->status)->toBe('withdrawn')->and(User::count())->toBe(0);
    $this->assertGuest();
});

test('keeps guest release management blocked outside localhost development', function (string $environment, string $ip, string $host): void {
    $this->app->instance('env', $environment);
    config(['ocs.local_guest_access' => true]);
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->getJson('http://'.$host.'/releases')->assertUnauthorized();
    $this->withSession(['_token' => 'blocked-guest-token'])
        ->postJson('http://'.$host.'/releases', ['_token' => 'blocked-guest-token'])->assertUnauthorized();
    expect(DesktopRelease::count())->toBe(0);
})->with([
    'production' => ['production', '127.0.0.1', '127.0.0.1'],
    'staging' => ['staging', '127.0.0.1', '127.0.0.1'],
    'remote IP' => ['local', '192.0.2.8', '127.0.0.1'],
    'remote host' => ['local', '127.0.0.1', 'central.example.test'],
]);

test('generates HTTPS release manager links behind a configured reverse proxy', function (): void {
    config(['trustedproxy.proxies' => '10.42.0.5']);
    $this->withServerVariables(['REMOTE_ADDR' => '10.42.0.5'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Port' => '443',
            'X-Forwarded-Host' => 'untrusted.example.test',
        ])
        ->get('http://central.example.test/login')
        ->assertOk()
        ->assertSee('https://central.example.test/release-admin.css', false)
        ->assertSee('https://central.example.test/login', false)
        ->assertDontSee('untrusted.example.test');
});

test('allows the deployed demo dashboard and release management without an account', function (): void {
    $this->app->instance('env', 'production');
    config(['ocs.demo_mode' => true, 'app.url' => 'https://central.example.test']);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.8']);
    $base = 'https://central.example.test';
    $this->get($base.'/')->assertRedirect('/releases');
    $this->get($base.'/releases')->assertOk()
        ->assertSee('Upload build baru')
        ->assertDontSee('Keluar');
    $this->get($base.'/login')->assertRedirect(route('releases.index'));
    $this->get($base.'/setup')->assertRedirect(route('releases.index'));
    $this->withSession(['_token' => 'demo-csrf-token'])
        ->post($base.'/setup', ['_token' => 'demo-csrf-token'])->assertNotFound();
    $this->post($base.'/releases', centralUploadForTest($this))->assertStatus(419);

    $invalid = centralUploadForTest($this);
    $invalid['signature'] = UploadedFile::fake()->createWithContent('setup.exe.sig', 'invalid signature');
    $this->post($base.'/releases', [...$invalid, '_token' => 'demo-csrf-token'])
        ->assertSessionHasErrors('signature');
    expect(DesktopRelease::count())->toBe(0);

    $this->post($base.'/releases', [...centralUploadForTest($this), '_token' => 'demo-csrf-token'])
        ->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    $release = DesktopRelease::sole();
    expect($release->status)->toBe('draft')->and($release->uploaded_by)->toBeNull();
    $this->get(route('releases.download', $release))->assertDownload();
    $this->get($base.'/api/v1/desktop/windows/x86_64/1.0.2')->assertNoContent();
    $this->post(route('releases.publish', $release), ['_token' => 'demo-csrf-token'])
        ->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    expect($release->fresh()->status)->toBe('published')->and($release->fresh()->published_by)->toBeNull();
    $this->get($base.'/api/v1/desktop/windows/x86_64/1.0.2')->assertOk()->assertJsonPath('version', '1.0.3');
    $this->post(route('releases.withdraw', $release), ['_token' => 'demo-csrf-token'])
        ->assertRedirect(route('releases.index'))->assertSessionHasNoErrors();
    expect($release->fresh()->status)->toBe('withdrawn')->and(User::count())->toBe(0);
    $this->assertGuest();
});

test('requires authentication again when deployed demo mode is disabled', function (): void {
    $this->app->instance('env', 'production');
    config(['ocs.demo_mode' => true]);
    $this->get('https://central.example.test/releases')->assertOk();
    config(['ocs.demo_mode' => false]);
    $this->get('https://central.example.test/releases')->assertRedirect(route('login'));
    $this->get('https://central.example.test/login')->assertOk();
});

test('resumable upload preserves exact bytes across multiple requests, retries and a lost completion response', function (): void {
    $admin = releaseAdminForTest();
    $this->actingAs($admin);
    $payload = 'MZ'.str_repeat("\0", 58).pack('V', 64)."PE\0\0".str_repeat('x', 2 * 1048576 + 23);
    $data = centralUploadForTest($this, '1.0.4', $payload);
    $metadata = fn (): array => [
        'version' => '1.0.4', 'size' => strlen($payload), 'notes' => $data['notes'],
        'signature' => $data['signature'],
    ];
    $start = $this->postJson('/releases/uploads', $metadata())->assertOk()
        ->assertJsonPath('offset', 0)->assertJsonPath('chunk_size', 1048576);
    $id = $start->json('upload_id');
    $base = '/releases/uploads/'.$id;
    $send = function (int $offset, int $length) use ($payload, $base) {
        return $this->postJson($base.'/chunk', [
            'offset' => $offset,
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', substr($payload, $offset, $length)),
        ]);
    };

    $send(1048576, 65536)->assertOk()->assertJsonPath('offset', 0);
    $send(0, 1048576)->assertOk()->assertJsonPath('offset', 1048576);
    $send(0, 1048576)->assertOk()->assertJsonPath('offset', 1048576);
    $this->postJson('/releases/uploads', $metadata())->assertOk()
        ->assertJsonPath('upload_id', $id)->assertJsonPath('offset', 1048576);
    $this->postJson($base.'/complete')->assertStatus(409);
    $send(1048576, 1048576)->assertOk()->assertJsonPath('offset', 2097152);
    $send(2097152, 1048576)->assertOk()->assertJsonPath('offset', strlen($payload));

    expect(DesktopRelease::count())->toBe(0);
    $this->postJson($base.'/complete')->assertOk()->assertJsonPath('completed', true);
    $release = DesktopRelease::sole();
    expect($release->status)->toBe('draft')
        ->and($release->size)->toBe(strlen($payload))
        ->and($release->uploaded_by)->toBe($admin->id)
        ->and($release->sha256)->toBe(hash('sha256', $payload));
    expect(Storage::disk('ocs_releases')->get($release->directory.'/setup.exe'))->toBe($payload);
    Storage::disk('ocs_releases')->assertMissing('uploads/'.$id.'/setup.part');
    $this->postJson('/releases/uploads', $metadata())->assertOk()->assertJsonPath('completed', true);
    expect(DesktopRelease::count())->toBe(1);
    $this->get('/api/v1/desktop/windows/x86_64/1.0.3')->assertNoContent();
    $this->post(route('releases.publish', $release))->assertSessionHasNoErrors();
    $this->get('/api/v1/desktop/windows/x86_64/1.0.3')->assertOk()->assertJsonPath('version', '1.0.4');
});

test('resumable upload rejects invalid signature metadata, invalid sizes, and tampered complete payloads', function (): void {
    $this->actingAs(releaseAdminForTest());
    $data = centralUploadForTest($this);
    $payload = file_get_contents($data['installer']->getRealPath());
    $metadata = [
        'version' => $data['version'], 'size' => strlen($payload),
        'signature' => $data['signature'],
    ];
    $this->postJson('/releases/uploads', [...$metadata, 'version' => '1.0.8'])->assertUnprocessable()->assertJsonValidationErrors('signature');
    $this->postJson('/releases/uploads', [...$metadata, 'size' => 1073741825])->assertUnprocessable()->assertJsonValidationErrors('size');
    $this->postJson('/releases/uploads', [...$metadata, 'signature' => UploadedFile::fake()->createWithContent('bad.sig', 'invalid')])
        ->assertUnprocessable()->assertJsonValidationErrors('signature');
    $id = $this->postJson('/releases/uploads', $metadata)->assertOk()->json('upload_id');
    $base = '/releases/uploads/'.$id;
    $this->postJson($base.'/chunk', [
        'offset' => 0, 'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $payload.'extra'),
    ])->assertUnprocessable()->assertJsonValidationErrors('chunk');
    $this->postJson($base.'/chunk', [
        'offset' => 0, 'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', str_repeat('x', 1048577)),
    ])->assertUnprocessable()->assertJsonValidationErrors('chunk');
    $tampered = substr($payload, 0, -1).'X';
    $this->postJson($base.'/chunk', [
        'offset' => 0, 'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $tampered),
    ])->assertOk()->assertJsonPath('offset', strlen($payload));
    $this->postJson($base.'/complete')->assertUnprocessable()->assertJsonValidationErrors('signature');
    expect(DesktopRelease::count())->toBe(0);
    Storage::disk('ocs_releases')->assertMissing('uploads/'.$id.'/setup.part');
    $this->postJson('/releases/uploads', $metadata)->assertOk()->assertJsonPath('offset', 0);
});

test('resumable upload requires release authorization and binds staging to its owner', function (): void {
    $data = centralUploadForTest($this);
    $payload = file_get_contents($data['installer']->getRealPath());
    $metadata = ['version' => $data['version'], 'size' => strlen($payload), 'signature' => $data['signature']];
    $this->postJson('/releases/uploads', $metadata)->assertUnauthorized();
    $this->actingAs(User::factory()->create())->postJson('/releases/uploads', $metadata)->assertForbidden();
    $admin = releaseAdminForTest();
    $this->actingAs($admin);
    $id = $this->postJson('/releases/uploads', $metadata)->assertOk()->json('upload_id');
    $base = '/releases/uploads/'.$id;
    $other = releaseAdminForTest();
    $this->actingAs($other);
    $this->postJson($base.'/chunk', [
        'offset' => 0, 'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $payload),
    ])->assertNotFound();
    $this->postJson($base.'/complete')->assertNotFound();
    $this->postJson($base.'/cancel')->assertNotFound();
    $this->actingAs($admin)->postJson($base.'/cancel')->assertNoContent();
    $this->postJson($base.'/complete')->assertNotFound();
    expect(DesktopRelease::count())->toBe(0);
});

test('resumable upload supports deployed guest demo mode while keeping CSRF protection', function (): void {
    $this->app->instance('env', 'production');
    config(['ocs.demo_mode' => true]);
    $data = centralUploadForTest($this);
    $payload = file_get_contents($data['installer']->getRealPath());
    $metadata = ['version' => $data['version'], 'size' => strlen($payload), 'signature' => $data['signature']];
    $this->postJson('/releases/uploads', $metadata)->assertStatus(419);
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('s', 40));
    $token = 'demo-upload-csrf';
    $this->withSession(['_token' => $token]);
    $id = $this->postJson('/releases/uploads', [...$metadata, '_token' => $token])->assertOk()->json('upload_id');
    $base = '/releases/uploads/'.$id;
    $chunk = fn (): array => ['offset' => 0, 'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $payload)];
    $this->postJson($base.'/chunk', $chunk())->assertStatus(419);
    $this->postJson($base.'/chunk', [...$chunk(), '_token' => $token])->assertOk();
    $this->postJson($base.'/complete')->assertStatus(419);
    $this->postJson($base.'/complete', ['_token' => $token])->assertOk()->assertJsonPath('completed', true);
    expect(DesktopRelease::sole()->uploaded_by)->toBeNull()->and(User::count())->toBe(0);
});

test('resumable upload prunes expired staging without touching release files', function (): void {
    $this->actingAs(releaseAdminForTest());
    $data = centralUploadForTest($this, '1.0.4');
    $payload = file_get_contents($data['installer']->getRealPath());
    $metadata = ['version' => '1.0.4', 'size' => strlen($payload), 'signature' => $data['signature']];
    $id = $this->postJson('/releases/uploads', $metadata)->assertOk()->json('upload_id');
    $disk = Storage::disk('ocs_releases');
    $path = 'uploads/'.$id.'/metadata.json';
    $meta = json_decode($disk->get($path), true, 512, JSON_THROW_ON_ERROR);
    $meta['touched_at'] = time() - 90000;
    $disk->put($path, json_encode($meta, JSON_THROW_ON_ERROR));
    $release = centralStoreForTest($this);
    expect(app(ResumableReleaseUpload::class)->prune())->toBe(1);
    $disk->assertMissing($path);
    $disk->assertExists($release->directory.'/setup.exe');
    expect(DesktopRelease::count())->toBe(1);
});

test('renders both named endpoints on the release upload form in deployed demo mode', function (): void {
    $this->app->instance('env', 'production');
    config(['ocs.demo_mode' => true]);
    $response = $this->get('https://central.example.test/releases')->assertOk();
    $document = new DOMDocument;
    $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $form = $document->getElementById('release-upload');
    expect($form)->not->toBeNull()
        ->and($form->getAttribute('data-upload-url'))->toBe('https://central.example.test/releases/uploads')
        ->and($form->getAttribute('data-success-url'))->toBe('https://central.example.test/releases');
    $response->assertSee('release-admin.js?v=3', false);
});
