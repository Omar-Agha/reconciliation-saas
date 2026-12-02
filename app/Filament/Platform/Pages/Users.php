<?php

declare(strict_types=1);

namespace App\Filament\Platform\Pages;

use App\Models\User;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

class Users extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.table-page';

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Users');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Users');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(User::query())
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable(),
                TextColumn::make('email')->label(__('Email address'))->searchable(),
                TextColumn::make('email_verified_at')->label(__('Email verified at'))->dateTime()->placeholder(__('Pending')),
                IconColumn::make('is_platform_admin')->label(__('Platform administrator'))->boolean(),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('No users found'));
    }
}
