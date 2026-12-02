<?php

declare(strict_types=1);

namespace App\Modules\IdentityAccess;

use Closure;
use Illuminate\Validation\Rules\Password;

final class AccountRules
{
    /** @return list<string|Password|Closure> */
    public static function password(): array
    {
        return [
            'bail', 'required', 'string', 'confirmed', Password::min(12),
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! self::hasValidPasswordByteLength($value)) {
                    $fail(__('identity.password_length'));
                }
            },
        ];
    }

    public static function hasValidPasswordByteLength(string $password): bool
    {
        return strlen($password) <= 72 && ! str_contains($password, "\0");
    }
}
