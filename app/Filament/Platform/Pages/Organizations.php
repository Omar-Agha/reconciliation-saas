<?php

declare(strict_types=1);

namespace App\Filament\Platform\Pages;

use App\Modules\Tenancy\Models\Organization;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

class Organizations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.table-page';

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Organizations');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Organizations');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Organization::query()->withCount('memberships'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable(),
                TextColumn::make('memberships_count')->label(__('Members'))->numeric()->sortable(),
                TextColumn::make('created_at')->label(__('Created'))->dateTime()->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('No organizations found'));
    }
}
