<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Tenancy\TenantContext;
use Closure;

final readonly class EstablishTenantContext
{
    public function __construct(private int $organizationId) {}

    public function handle(object $job, Closure $next): mixed
    {
        return app(TenantContext::class)->runForOrganization($this->organizationId, fn (): mixed => $next($job));
    }
}
