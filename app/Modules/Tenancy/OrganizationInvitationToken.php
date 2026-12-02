<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use LogicException;

final class OrganizationInvitationToken
{
    public static function forNonce(string $nonce): string
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new LogicException('An application key is required to issue organization invitations.');
        }

        return hash_hmac('sha256', 'organization-invitation:v1:'.$nonce, $key);
    }

    public static function digest(string $token): string
    {
        return hash('sha256', $token);
    }
}
