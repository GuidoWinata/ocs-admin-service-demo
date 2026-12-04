<?php

use App\Http\Controllers\DesktopReleaseController;
use App\Models\DesktopRelease;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/desktop/windows/x86_64')->group(function (): void {
    Route::get('artifacts/{version}/signature', [DesktopReleaseController::class, 'signature'])
        ->where('version', DesktopRelease::VERSION_PATTERN)->name('desktop.signature');
    Route::get('artifacts/{version}', [DesktopReleaseController::class, 'download'])
        ->where('version', DesktopRelease::VERSION_PATTERN)->name('desktop.download');
    Route::get('{current}', [DesktopReleaseController::class, 'latest'])
        ->where('current', DesktopRelease::VERSION_PATTERN)->middleware('throttle:120,1')->name('desktop.latest');
});
