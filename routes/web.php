<?php

use App\Http\Controllers\ReleaseAdminController;
use App\Http\Controllers\ReleaseAuthController;
use App\Http\Controllers\ReleaseUploadController;
use App\Http\Middleware\AuthenticateReleaseManager;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/releases');
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [ReleaseAuthController::class, 'loginForm'])->name('login');
    Route::post('/login', [ReleaseAuthController::class, 'login'])->middleware('throttle:5,1')->name('login.store');
    Route::get('/setup', [ReleaseAuthController::class, 'setupForm'])->name('setup');
    Route::post('/setup', [ReleaseAuthController::class, 'setup'])->middleware('throttle:5,1')->name('setup.store');
});
Route::post('/logout', [ReleaseAuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::middleware([AuthenticateReleaseManager::class, 'can:manage-releases'])->prefix('releases')->name('releases.')->group(function (): void {
    Route::get('/', [ReleaseAdminController::class, 'index'])->name('index');
    Route::post('/', [ReleaseAdminController::class, 'store'])->name('store');
    Route::post('/uploads', [ReleaseUploadController::class, 'start'])->middleware('throttle:30,1,ocs-upload-start')->name('uploads.start');
    Route::post('/uploads/{upload}/chunk', [ReleaseUploadController::class, 'append'])->whereUuid('upload')->middleware('throttle:600,1,ocs-upload-chunk')->name('uploads.chunk');
    Route::post('/uploads/{upload}/complete', [ReleaseUploadController::class, 'complete'])->whereUuid('upload')->middleware('throttle:30,1,ocs-upload-complete')->name('uploads.complete');
    Route::post('/uploads/{upload}/cancel', [ReleaseUploadController::class, 'cancel'])->whereUuid('upload')->middleware('throttle:30,1,ocs-upload-cancel')->name('uploads.cancel');
    Route::post('/{release}/publish', [ReleaseAdminController::class, 'publish'])->name('publish');
    Route::post('/{release}/withdraw', [ReleaseAdminController::class, 'withdraw'])->name('withdraw');
    Route::get('/{release}/download', [ReleaseAdminController::class, 'download'])->name('download');
    Route::get('/{release}/signature', [ReleaseAdminController::class, 'signature'])->name('signature');
});
