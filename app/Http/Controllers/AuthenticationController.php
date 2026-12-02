<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\IdentityAccess\AccountRules;
use App\Modules\IdentityAccess\Actions\RegisterUser;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticationController
{
    public function login(Request $request): Response
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:256'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $key = 'login:'.hash('sha256', $credentials['email'].'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages(['email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => (int) ceil($seconds / 60),
            ])]);
        }

        if (! AccountRules::hasValidPasswordByteLength($credentials['password'])
            || ! Auth::attempt(['email' => $credentials['email'], 'password' => $credentials['password']], $request->boolean('remember'))) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate(true);

        /** @var User $user */
        $user = $request->user();

        return $user->hasVerifiedEmail()
            ? Inertia::location(redirect()->intended('/app'))
            : to_route('verification.notice');
    }

    public function register(Request $request, RegisterUser $register): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'email' => ['required', 'string', 'email:rfc', 'max:254', 'unique:users,email'],
            'password' => AccountRules::password(),
        ]);

        $account = $register->execute($data['name'], $data['email'], $data['password']);
        Auth::login($account);
        $request->session()->regenerate(true);
        event(new Registered($account));

        return to_route('verification.notice');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return to_route('home');
    }
}
