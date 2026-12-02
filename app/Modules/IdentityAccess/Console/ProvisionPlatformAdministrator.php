<?php

declare(strict_types=1);

namespace App\Modules\IdentityAccess\Console;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ProvisionPlatformAdministrator extends Command
{
    protected $signature = 'platform:grant-admin {email : Email of an existing verified account} {--yes : Confirm the grant without prompting}';

    protected $description = 'Grant platform administrator access to an existing verified account';

    public function handle(RecordAuditEvent $audit): int
    {
        $email = User::normalizeEmail((string) $this->argument('email'));

        if (! $this->option('yes') && ! $this->confirm("Grant platform administrator access to {$email}?")) {
            return self::FAILURE;
        }

        return DB::transaction(function () use ($email, $audit): int {
            $target = User::query()->where('email', $email)->lockForUpdate()->first();

            if ($target === null || ! $target->hasVerifiedEmail()) {
                $this->error('Provide the email of an existing verified account.');

                return self::FAILURE;
            }

            if ($target->is_platform_admin) {
                $this->info('The account already has platform administrator access.');

                return self::SUCCESS;
            }

            $target->forceFill(['is_platform_admin' => true])->save();
            $audit->execute(AuditAction::PlatformAdministratorProvisioned, $target, actorLabel: 'artisan:platform:grant-admin');

            return self::SUCCESS;
        });
    }
}
