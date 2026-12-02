<?php

declare(strict_types=1);

namespace App\Modules\IdentityAccess\Actions;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;

final class VerifyEmailAddress
{
    public function execute(User $actor, string $emailHash): void
    {
        DB::transaction(function () use ($actor, $emailHash): void {
            $account = User::query()->lockForUpdate()->findOrFail($actor->getKey());

            if (! hash_equals(sha1($account->getEmailForVerification()), $emailHash)) {
                throw new AuthorizationException;
            }

            if (! $account->hasVerifiedEmail() && $account->markEmailAsVerified()) {
                DB::afterCommit(static fn () => event(new Verified($account)));
            }
        });

        $actor->refresh();
    }
}
