<?php

declare(strict_types=1);

namespace App\Filament\Customer;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

class CustomerAccess
{
    public function __construct(private readonly TenantContext $context, private readonly Request $request) {}

    /**
     * @template TValue
     *
     * @param  Closure(User, TenantContext): TValue  $callback
     * @return TValue
     */
    public function run(Closure $callback): mixed
    {
        $actor = Filament::auth()->user();
        $organization = Filament::getTenant();

        abort_unless($actor instanceof User && $organization instanceof Organization, 403);

        // Establish application context around the operation on both full requests and Livewire updates.
        return $this->context->runForRequestMember(
            $this->request,
            $actor,
            $organization,
            fn () => $callback($actor, $this->context),
        );
    }

    public function allows(OrganizationPermission $permission): bool
    {
        if (! Filament::getTenant() instanceof Organization || ! Filament::auth()->user() instanceof User) {
            return false;
        }

        return $this->run(fn (User $actor, TenantContext $context): bool => $context->membership()->role->allows($permission));
    }

    /**
     * @return array<string, string>
     */
    public function assignableRoles(): array
    {
        return $this->run(function (User $actor, TenantContext $context): array {
            $role = $context->membership()->role;
            $options = [];

            foreach (OrganizationRole::cases() as $candidate) {
                if ($role->canAssign($candidate)) {
                    $options[$candidate->value] = $candidate->label();
                }
            }

            return $options;
        });
    }
}
