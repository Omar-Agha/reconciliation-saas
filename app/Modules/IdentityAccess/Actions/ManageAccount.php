<?php

declare(strict_types=1);

namespace App\Modules\IdentityAccess\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\IdentityAccess\AccountRules;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ManageAccount
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function update(User $actor, string $name, string $email, ?string $currentPassword): User
    {
        $email = User::normalizeEmail($email);

        try {
            return DB::transaction(function () use ($actor, $name, $email, $currentPassword): User {
                $account = User::query()->lockForUpdate()->findOrFail($actor->getKey());
                $account->name = $name;

                if ($account->email === $email) {
                    $account->save();

                    return $account;
                }

                $this->verifyCurrentPassword($account, $currentPassword);
                Password::deleteToken($account);
                $account->forceFill([
                    'email' => $email,
                    'email_verified_at' => null,
                    'password' => Hash::make((string) $currentPassword),
                    'remember_token' => Str::random(60),
                ])->save();
                $this->audit->execute(AuditAction::AccountEmailChanged, $account, $account);

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('identity.email_unavailable')]);
        }
    }

    public function changePassword(User $actor, string $currentPassword, string $newPassword): User
    {
        return DB::transaction(function () use ($actor, $currentPassword, $newPassword): User {
            $account = User::query()->lockForUpdate()->findOrFail($actor->getKey());
            $this->verifyCurrentPassword($account, $currentPassword);
            Password::deleteToken($account);
            $this->setPassword($account, $newPassword);

            return $account;
        });
    }

    /** @param array{email: string, password: string, password_confirmation: string, token: string} $credentials */
    public function resetPassword(array $credentials): string
    {
        return DB::transaction(function () use ($credentials): string {
            User::query()->where('email', $credentials['email'])->lockForUpdate()->first();

            return Password::reset($credentials, function (User $account, string $password): void {
                $this->setPassword($account, $password);
                DB::afterCommit(static fn () => event(new PasswordReset($account)));
            });
        });
    }

    private function verifyCurrentPassword(User $account, ?string $password): void
    {
        if ($password === null || ! AccountRules::hasValidPasswordByteLength($password) || ! Hash::check($password, $account->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => __('identity.current_password_invalid')]);
        }
    }

    private function setPassword(User $account, string $password): void
    {
        $account->forceFill([
            'password' => Hash::make($password),
            'remember_token' => Str::random(60),
        ])->save();

        $this->audit->execute(AuditAction::AccountPasswordChanged, $account, $account);
    }
}
