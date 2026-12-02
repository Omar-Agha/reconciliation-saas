<?php

declare(strict_types=1);

namespace App\Filament\Platform\Pages;

use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\OrganizationMembership;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

class Memberships extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.table-page';

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Memberships');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Memberships');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(OrganizationMembership::query()->with(['organization', 'user']))
            ->columns([
                TextColumn::make('organization.name')->label(__('Organization'))->searchable(),
                TextColumn::make('user.name')->label(__('Name'))->searchable(),
                TextColumn::make('user.email')->label(__('Email address'))->searchable(),
                TextColumn::make('role')->label(__('Role'))->formatStateUsing(fn (OrganizationRole $state): string => $state->label())->badge(),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('No memberships found'));
    }
}
