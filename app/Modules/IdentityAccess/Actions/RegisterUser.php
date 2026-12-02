<?php

declare(strict_types=1);

namespace App\Modules\IdentityAccess\Actions;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class RegisterUser
{
    public function execute(string $name, string $email, string $password): User
    {
        try {
            return User::query()->create(compact('name', 'email', 'password'));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('identity.email_unavailable')]);
        }
    }
}
