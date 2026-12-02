<?php

declare(strict_types=1);

use App\Modules\Tenancy\Actions\CreateOrganization;
use Database\Seeders\DevelopmentSeeder;

it('refuses to create synthetic fixtures outside the local environment', function (): void {
    expect(fn () => app(DevelopmentSeeder::class)->run(app(CreateOrganization::class)))
        ->toThrow(RuntimeException::class, 'Development fixtures require APP_ENV=local.');

    $this->assertDatabaseCount('organizations', 0);
    $this->assertDatabaseCount('users', 0);
});
