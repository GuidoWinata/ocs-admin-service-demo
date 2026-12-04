<?php

namespace App\Http\Requests;

use App\Models\DesktopRelease;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreDesktopReleaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-releases');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'regex:/^'.DesktopRelease::VERSION_PATTERN.'$/D', Rule::unique('desktop_releases', 'version')],
            'notes' => ['nullable', 'string', 'max:10000'],
            'installer' => ['required', 'file', 'extensions:exe', 'max:'.config('ocs.max_installer_kb')],
            'signature' => ['required', 'file', 'extensions:sig', 'max:16'],
        ];
    }

    public function messages(): array
    {
        return [
            'version.regex' => 'Gunakan versi stabil seperti 1.0.3, tanpa awalan v.',
            'version.unique' => 'Versi ini sudah ada. Build ulang dengan versi baru; artefak lama tidak boleh ditimpa.',
            'installer.max' => 'Ukuran installer maksimum 1 GiB.',
            'installer.extensions' => 'Pilih installer Tauri NSIS dengan ekstensi .exe.',
            'signature.extensions' => 'Pilih file .sig yang dibuat bersama installer.',
        ];
    }
}
