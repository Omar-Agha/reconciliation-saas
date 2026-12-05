<?php

declare(strict_types=1);

namespace App\Filament\Customer\Transactions;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Queries\CustomerTransactionAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * @template TModel of Model
 *
 * @extends resource<TModel>
 */
abstract class CustomerTransactionsResource extends Resource
{
    protected static bool $isScopedToTenant = false;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('transactions.navigation');
    }

    protected static function recordLink(): Action
    {
        // List results already passed the tenant read query. The detail route authorizes its own request.
        return Action::make('view')->label(__('filament-actions::view.single.label'))->icon(Heroicon::Eye)->color('gray')
            ->url(fn (Model $record): string => static::getUrl('view', ['record' => $record]));
    }

    /** @return ?TModel */
    public static function resolveRecordRouteBinding(int|string $key, ?Closure $modifyQuery = null): ?Model
    {
        $id = TransactionDisplay::filterId($key);
        if ($id === null) {
            return null;
        }
        $query = static::getRecordRouteBindingEloquentQuery();

        return ($modifyQuery === null ? $query : ($modifyQuery($query) ?? $query))->whereKey($id)->first();
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        if (! in_array($action, ['viewAny', 'view'], true) || Filament::getTenant() === null
            || ! Filament::auth()->user() instanceof User) {
            return Response::deny();
        }

        try {
            return app(CustomerAccess::class)->run(function (User $actor, TenantContext $tenant) use ($record): Response {
                app(CustomerTransactionAccess::class)->member($actor);

                return $record === null || (int) $record->getAttribute('organization_id') === $tenant->organizationId()
                    ? Response::allow()
                    : Response::deny();
            });
        } catch (AuthorizationException) {
            return Response::deny();
        }
    }
}
