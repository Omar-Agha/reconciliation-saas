<?php

declare(strict_types=1);

namespace App\Filament\Customer\Exceptions;

use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Modules\Exceptions\CaseStatus;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Illuminate\Database\Eloquent\Builder;

final class ListExceptionCases extends ListRecords
{
    protected static string $resource = ExceptionCaseResource::class;

    public function getTabsContentComponent(): View
    {
        return View::make('filament.customer.exceptions.tabs');
    }

    /** @return array<string,Tab> */
    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make(__('exceptions.all'))];
        foreach (CaseStatus::cases() as $status) {
            $tabs[$status->value] = Tab::make(__('exceptions.statuses.'.$status->value))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('exception_cases.status', $status->value));
        }
        foreach (['mine', 'unassigned'] as $assignment) {
            $tabs[$assignment] = Tab::make(__('exceptions.'.$assignment))
                ->modifyQueryUsing(fn (Builder $query) => ExceptionCaseResource::assignment($query, $assignment));
        }

        return $tabs;
    }
}
