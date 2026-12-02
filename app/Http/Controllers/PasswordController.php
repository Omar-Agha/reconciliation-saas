<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\IdentityAccess\AccountRules;
use App\Modules\IdentityAccess\Actions\ManageAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class PasswordController
{
    public function sendResetLink(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']]);
        Password::sendResetLink($credentials);

        return back()->with('status', __('identity.reset_link_requested'));
    }

    public function resetForm(Request $request, string $token): Response
    {
        $email = $request->query('email');

        return Inertia::render('auth/ResetPassword', [
            'email' => is_string($email) ? $email : '',
            'token' => $token,
        ]);
    }

    public function reset(Request $request, ManageAccount $accounts): RedirectResponse
    {
        /** @var array{email: string, password: string, password_confirmation: string, token: string} $data */
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => AccountRules::password(),
            'password_confirmation' => ['required', 'string'],
            'token' => ['required', 'string', 'max:128'],
        ]);

        if ($accounts->resetPassword($data) !== Password::PasswordReset) {
            throw ValidationException::withMessages(['email' => __(Password::InvalidToken)]);
        }

        return to_route('login')->with('status', __(Password::PasswordReset));
    }
}
