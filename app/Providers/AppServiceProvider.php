<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateReleaseManager;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::define('manage-releases', fn (?User $user): bool => AuthenticateReleaseManager::allowsGuest(request()) || $user?->is_release_admin === true);
    }
}
