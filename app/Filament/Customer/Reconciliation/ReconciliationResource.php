<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** @template TModel of Model
 * @extends resource<TModel>
 */
abstract class ReconciliationResource extends Resource
{
    protected static bool $isScopedToTenant = false;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('reconciliation.navigation');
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
                app(ReconciliationAccess::class)->organizationForRead($actor);

                return $record === null || (int) $record->getAttribute('organization_id') === $tenant->organizationId()
                    ? Response::allow() : Response::deny();
            });
        } catch (AuthorizationException) {
            return Response::deny();
        }
    }

    protected static function customerTable(Table $table): Table
    {
        return $table->paginationMode(PaginationMode::Cursor)->paginated([15, 30, 50])->defaultPaginationPageOption(15)
            ->recordActions([Action::make('view')->label(__('reconciliation.view'))->icon(Heroicon::Eye)
                ->url(fn (Model $record): string => static::getUrl('view', ['record' => $record]))])
            ->emptyStateHeading(__('reconciliation.empty_list'));
    }
}
