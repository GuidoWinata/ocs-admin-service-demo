<?php

namespace App\Models;

use App\Support\ReleaseUrl;
use Database\Factories\DesktopReleaseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['version', 'version_major', 'version_minor', 'version_patch', 'notes', 'directory', 'signature', 'sha256', 'size', 'status', 'uploaded_by', 'published_by', 'published_at'])]
class DesktopRelease extends Model
{
    /** @use HasFactory<DesktopReleaseFactory> */
    use HasFactory;

    public const VERSION_PATTERN = '(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})';

    protected function casts(): array
    {
        return ['published_at' => 'immutable_datetime', 'size' => 'integer'];
    }

    public function downloadUrl(): string
    {
        return ReleaseUrl::route('desktop.download', ['version' => $this->version]);
    }

    public function signatureUrl(): string
    {
        return ReleaseUrl::route('desktop.signature', ['version' => $this->version]);
    }
}
