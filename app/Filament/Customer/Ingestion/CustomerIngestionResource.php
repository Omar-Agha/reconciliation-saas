<?php

declare(strict_types=1);

namespace App\Filament\Customer\Ingestion;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * @template TModel of Model
 *
 * @extends resource<TModel>
 */
abstract class CustomerIngestionResource extends Resource
{
    protected static bool $isScopedToTenant = false;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('Data Management');
    }

    public static function resolveRecordRouteBinding(int|string $key, ?Closure $modifyQuery = null): ?Model
    {
        if (filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return null;
        }

        return parent::resolveRecordRouteBinding($key, $modifyQuery);
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        if (Filament::getTenant() === null || ! Filament::auth()->user() instanceof User) {
            return Response::deny();
        }

        return app(CustomerAccess::class)->run(fn (): Response => parent::getAuthorizationResponse($action, $record));
    }
}
