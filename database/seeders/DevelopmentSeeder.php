<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Tenancy\Actions\CreateOrganization;
use App\Modules\Tenancy\Enums\OrganizationRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class DevelopmentSeeder extends Seeder
{
    public function run(CreateOrganization $createOrganization): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('Development fixtures require APP_ENV=local.');
        }

        $accounts = [
            'north-owner@reconciliation.example.test' => 'Avery North',
            'harbor-owner@reconciliation.example.test' => 'Jordan Harbor',
            'admin@reconciliation.example.test' => 'Morgan Team',
            'analyst@reconciliation.example.test' => 'Sam Accounts',
            'viewer@reconciliation.example.test' => 'Taylor Review',
            'platform@reconciliation.example.test' => 'Casey Platform',
        ];

        if (User::query()->whereIn('email', array_keys($accounts))->exists()) {
            $this->command?->warn('A development fixture uses an existing email. No accounts were changed.');

            return;
        }

        $password = Str::password(24);

        DB::transaction(function () use ($accounts, $password, $createOrganization): void {
            $users = [];

            foreach ($accounts as $email => $name) {
                $users[$email] = User::factory()->create(['email' => $email, 'name' => $name, 'password' => $password]);
            }

            $north = $createOrganization->execute($users['north-owner@reconciliation.example.test'], 'North Ledger Demo');
            $harbor = $createOrganization->execute($users['harbor-owner@reconciliation.example.test'], 'Harbor Commerce Demo');
            $analyst = $users['analyst@reconciliation.example.test'];

            $north->memberships()->create(['user_id' => $users['admin@reconciliation.example.test']->id, 'role' => OrganizationRole::Admin]);
            $north->memberships()->create(['user_id' => $analyst->id, 'role' => OrganizationRole::Analyst]);
            $north->memberships()->create(['user_id' => $users['viewer@reconciliation.example.test']->id, 'role' => OrganizationRole::Viewer]);
            $harbor->memberships()->create(['user_id' => $analyst->id, 'role' => OrganizationRole::Viewer]);

            if ($this->command?->call('platform:grant-admin', ['email' => 'platform@reconciliation.example.test', '--yes' => true]) !== 0) {
                throw new RuntimeException('Could not provision the development platform administrator.');
            }
        });

        $this->command?->info('Synthetic accounts: '.implode(', ', array_keys($accounts)));
        $this->command?->info("Generated local fixture password (shown once): {$password}");
    }
}
