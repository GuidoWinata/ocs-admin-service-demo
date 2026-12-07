<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;

class AuthenticateReleaseManager extends Authenticate
{
    public static function allowsGuest(Request $request): bool
    {
        if (config('ocs.demo_mode') === true) {
            return true;
        }

        return app()->environment('local')
            && config('ocs.local_guest_access') === true
            && in_array($request->ip(), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
    }

    public function handle($request, Closure $next, ...$guards): mixed
    {
        if (self::allowsGuest($request)) {
            return $next($request);
        }

        return parent::handle($request, $next, ...$guards);
    }
}
