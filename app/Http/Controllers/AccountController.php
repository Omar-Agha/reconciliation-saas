<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\IdentityAccess\AccountRules;
use App\Modules\IdentityAccess\Actions\ManageAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

final class AccountController
{
    public function update(Request $request, ManageAccount $accounts): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'email' => ['required', 'string', 'email:rfc', 'max:254', Rule::unique('users')->ignore($user)],
            'current_password' => ['nullable', 'string', 'max:256'],
        ]);

        $updated = $accounts->update($user, $data['name'], $data['email'], $data['current_password'] ?? null);
        Auth::setUser($updated);

        if ($user->email !== $updated->email) {
            $request->session()->regenerate(true);
            $updated->sendEmailVerificationNotification();

            return to_route('verification.notice')->with('status', __('identity.verification_sent'));
        }

        return back()->with('status', __('identity.account_saved'));
    }

    public function changePassword(Request $request, ManageAccount $accounts): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:256'],
            'password' => AccountRules::password(),
        ]);

        Auth::setUser($accounts->changePassword($user, $data['current_password'], $data['password']));
        $request->session()->regenerate(true);

        return back()->with('status', __('identity.password_changed'));
    }
}
