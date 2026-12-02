<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\IdentityAccess\Actions\VerifyEmailAddress;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

final class EmailVerificationController
{
    public function notice(Request $request): InertiaResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $user->hasVerifiedEmail()
            ? Inertia::location(redirect()->intended('/app'))
            : Inertia::render('auth/VerifyEmail');
    }

    public function verify(EmailVerificationRequest $request, VerifyEmailAddress $verification): Response
    {
        /** @var User $user */
        $user = $request->user();

        $verification->execute($user, (string) $request->route('hash'));

        return Inertia::location(redirect()->intended('/app'));
    }

    public function resend(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return Inertia::location(redirect()->intended('/app'));
        }

        $user->sendEmailVerificationNotification();

        return back()->with('status', __('identity.verification_sent'));
    }
}
