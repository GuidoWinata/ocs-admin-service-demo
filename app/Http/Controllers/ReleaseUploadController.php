<?php

namespace App\Http\Controllers;

use App\Models\DesktopRelease;
use App\Services\ResumableReleaseUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class ReleaseUploadController extends Controller
{
    public function __construct(private ResumableReleaseUpload $uploads) {}

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'regex:/^'.DesktopRelease::VERSION_PATTERN.'$/D', 'max:32'],
            'size' => ['required', 'integer', 'min:68', 'max:'.(config('ocs.max_installer_kb') * 1024)],
            'notes' => ['nullable', 'string', 'max:10000'],
            'signature' => ['required', 'file', 'extensions:sig', 'max:8'],
        ]);
        $signature = file_get_contents($request->file('signature')->getRealPath());
        if ($signature === false) {
            throw ValidationException::withMessages(['signature' => 'File signature tidak dapat dibaca.']);
        }

        return response()->json($this->uploads->start(
            $this->owner($request), $data['version'], (int) $data['size'], trim($signature), $data['notes'] ?? '',
        ))->header('Cache-Control', 'no-store');
    }

    public function append(Request $request, string $upload): JsonResponse
    {
        $data = $request->validate([
            'offset' => ['required', 'integer', 'min:0', 'max:'.(config('ocs.max_installer_kb') * 1024)],
            'chunk' => ['required', 'file', 'max:'.(ResumableReleaseUpload::MAX_CHUNK_BYTES / 1024)],
        ]);

        return response()->json($this->uploads->append(
            $this->owner($request), $upload, (int) $data['offset'], $request->file('chunk'),
        ))->header('Cache-Control', 'no-store');
    }

    public function complete(Request $request, string $upload): JsonResponse
    {
        $result = $this->uploads->complete($this->owner($request), $upload, $request->user()?->id);
        $request->session()->flash('status', 'Versi '.$result['version'].' berhasil diunggah dan diverifikasi sebagai draft.');

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $request, string $upload): Response
    {
        $this->uploads->cancel($this->owner($request), $upload);

        return response()->noContent();
    }

    private function owner(Request $request): string
    {
        return hash('sha256', $request->user() ? 'user:'.$request->user()->id : 'session:'.$request->session()->getId());
    }
}
