<?php

namespace App\Http\Controllers;

use App\Models\DesktopRelease;
use App\Services\DesktopReleaseStore;
use App\Support\ReleaseUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DesktopReleaseController extends Controller
{
    public function __construct(private DesktopReleaseStore $store) {}

    public function latest(string $current): JsonResponse|Response
    {
        try {
            ReleaseUrl::base();
        } catch (InvalidArgumentException) {
            return response()->json(['message' => 'Konfigurasi URL rilis belum valid. Hubungi administrator.'], 503)->header('Cache-Control', 'no-store');
        }

        $release = DesktopRelease::query()->where('status', 'published')
            ->orderByDesc('version_major')->orderByDesc('version_minor')->orderByDesc('version_patch')->first();
        if (! $release || ! version_compare($release->version, $current, '>')) {
            return response()->noContent()->header('Cache-Control', 'no-store');
        }
        try {
            $this->store->assertComplete($release);
        } catch (ValidationException) {
            return response()->json(['message' => 'Artefak rilis belum tersedia lengkap.'], 503)->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'version' => $release->version, 'notes' => $release->notes,
            'pub_date' => $release->published_at->toIso8601String(),
            'url' => $release->downloadUrl(), 'signature' => $release->signature,
        ])->header('Cache-Control', 'no-store');
    }

    public function download(string $version): BinaryFileResponse
    {
        return $this->artifact($version, false);
    }

    public function signature(string $version): BinaryFileResponse
    {
        return $this->artifact($version, true);
    }

    private function artifact(string $version, bool $signature): BinaryFileResponse
    {
        $release = DesktopRelease::query()->where('version', $version)->where('status', 'published')->firstOrFail();
        try {
            $this->store->assertComplete($release);
        } catch (ValidationException) {
            abort(503, 'Artefak rilis tidak lengkap.');
        }
        $suffix = $signature ? '.sig' : '';

        return response()->download(
            $this->store->disk()->path($release->directory.'/setup.exe'.$suffix),
            'One-Click-School_'.$release->version.'_x64-setup.exe'.$suffix,
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'],
        );
    }
}
