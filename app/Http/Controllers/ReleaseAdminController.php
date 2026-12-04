<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDesktopReleaseRequest;
use App\Models\DesktopRelease;
use App\Services\DesktopReleaseStore;
use App\Support\ReleaseUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReleaseAdminController extends Controller
{
    public function __construct(private DesktopReleaseStore $store) {}

    public function index(): View
    {
        $updaterUrl = null;
        $urlError = null;
        try {
            $updaterUrl = ReleaseUrl::updaterEndpoint();
        } catch (InvalidArgumentException $error) {
            $urlError = $error->getMessage();
        }

        return view('releases.index', [
            'releases' => DesktopRelease::query()->orderByDesc('version_major')->orderByDesc('version_minor')->orderByDesc('version_patch')->paginate(15),
            'updaterUrl' => $updaterUrl,
            'urlError' => $urlError,
            'signingReady' => filled(config('ocs.tauri_public_key')) && extension_loaded('sodium'),
        ]);
    }

    public function store(StoreDesktopReleaseRequest $request): RedirectResponse
    {
        $release = $this->store->store(
            $request->file('installer'), $request->file('signature'),
            $request->validated('version'), $request->validated('notes'), $request->user()?->id,
        );

        return to_route('releases.index')->with('status', 'Versi '.$release->version.' berhasil diunggah dan diverifikasi sebagai draft. Pilih Publikasikan untuk menawarkannya ke aplikasi.');
    }

    public function publish(Request $request, DesktopRelease $release): RedirectResponse
    {
        $this->store->publish($release, $request->user()?->id);

        return to_route('releases.index')->with('status', 'Versi '.$release->version.' dipublikasikan. Tauri akan menemukannya pada pemeriksaan berikutnya.');
    }

    public function withdraw(DesktopRelease $release): RedirectResponse
    {
        $release->update(['status' => 'withdrawn']);

        return to_route('releases.index')->with('status', 'Versi '.$release->version.' ditarik dari endpoint publik. Aplikasi yang sudah diperbarui tidak diturunkan versinya.');
    }

    public function download(DesktopRelease $release): BinaryFileResponse
    {
        return $this->artifact($release, false);
    }

    public function signature(DesktopRelease $release): BinaryFileResponse
    {
        return $this->artifact($release, true);
    }

    private function artifact(DesktopRelease $release, bool $signature): BinaryFileResponse
    {
        $this->store->assertComplete($release);
        $suffix = $signature ? '.sig' : '';

        return response()->download(
            $this->store->disk()->path($release->directory.'/setup.exe'.$suffix),
            'One-Click-School_'.$release->version.'_x64-setup.exe'.$suffix,
            ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }
}
