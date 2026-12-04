<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthenticateReleaseManager;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReleaseAuthController extends Controller
{
    public function loginForm(Request $request): View|RedirectResponse
    {
        if (AuthenticateReleaseManager::allowsGuest($request)) {
            return to_route('releases.index');
        }

        return view('releases.auth', ['setup' => false, 'canSetup' => $this->canSetup($request)]);
    }

    public function login(Request $request): RedirectResponse
    {
        if (AuthenticateReleaseManager::allowsGuest($request)) {
            return to_route('releases.index');
        }
        $validated = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        if (! Auth::attempt([...$validated, 'is_release_admin' => true])) {
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi admin tidak sesuai.']);
        }
        $request->session()->regenerate();

        return redirect()->intended(route('releases.index'));
    }

    public function setupForm(Request $request): View|RedirectResponse
    {
        if (AuthenticateReleaseManager::allowsGuest($request)) {
            return to_route('releases.index');
        }
        abort_unless($this->canSetup($request), 404);

        return view('releases.auth', ['setup' => true, 'canSetup' => true]);
    }

    public function setup(Request $request): RedirectResponse
    {
        abort_unless($this->canSetup($request), 404);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => [
                'required', 'string', 'confirmed', Password::min(12),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > 72) {
                        $fail('Kata sandi maksimum 72 byte. Huruf atau simbol non-ASCII dapat memakai lebih dari satu byte.');
                    }
                },
            ],
        ]);
        $user = Cache::lock('ocs-first-release-admin', 15)->block(3, function () use ($request, $validated): User {
            abort_unless($this->canSetup($request), 404);
            $user = new User($validated);
            $user->is_release_admin = true;
            $user->save();

            return $user;
        });
        Auth::login($user);
        $request->session()->regenerate();

        return to_route('releases.index')->with('status', 'Akun admin dibuat. Anda dapat mengunggah hasil build.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login');
    }

    private function canSetup(Request $request): bool
    {
        return app()->environment('local')
            && ! AuthenticateReleaseManager::allowsGuest($request)
            && in_array($request->ip(), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['127.0.0.1', 'localhost', '::1', '[::1]'], true)
            && ! User::query()->where('is_release_admin', true)->exists();
    }
}
