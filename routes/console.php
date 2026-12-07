<?php

use App\Services\ResumableReleaseUpload;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ocs:uploads:prune', function (ResumableReleaseUpload $uploads): void {
    $this->info('Expired upload sessions removed: '.$uploads->prune());
})->purpose('Remove expired private upload staging sessions');
