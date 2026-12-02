<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Tenancy\Actions\AcceptOrganizationInvitation;
use App\Modules\Tenancy\Actions\FindOrganizationInvitation;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

final class OrganizationInvitationController
{
    private const SessionKey = 'organization_invitation';

    public function show(Request $request, FindOrganizationInvitation $find): InertiaResponse|RedirectResponse
    {
        $token = $this->sessionToken($request);
        $user = $request->user();

        if (! $user instanceof User || ! $user->hasVerifiedEmail()) {
            $request->session()->put('url.intended', route('invitations.show', absolute: false));

            return $user ? to_route('verification.notice') : to_route('login');
        }

        $invitation = $find->execute($user, $token);

        return Inertia::render('tenancy/Invitation', ['invitation' => [
            'id' => (string) $invitation->getKey(),
            'organization' => $invitation->organization->name,
            'role' => $invitation->role->value,
        ]]);
    }

    public function capture(Request $request): RedirectResponse
    {
        $token = $request->input('token');
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 404);
        $request->session()->put(self::SessionKey, Crypt::encryptString($token));

        return to_route('invitations.show');
    }

    public function accept(Request $request, FindOrganizationInvitation $find, AcceptOrganizationInvitation $accept): Response
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['invitation_id' => ['required', 'integer']]);
        $token = $this->sessionToken($request);
        $invitation = $find->execute($user, $token);
        abort_unless((string) $invitation->getKey() === (string) $data['invitation_id'], 409);

        $membership = $accept->execute($user, $token);
        $request->session()->forget(self::SessionKey);

        return Inertia::location(route('filament.customer.pages.dashboard', ['tenant' => $membership->organization]));
    }

    private function sessionToken(Request $request): string
    {
        $encrypted = $request->session()->get(self::SessionKey);
        abort_unless(is_string($encrypted), 404);

        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            $request->session()->forget(self::SessionKey);
            abort(404);
        }
    }
}
