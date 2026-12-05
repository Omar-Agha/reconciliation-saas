<?php

declare(strict_types=1);

namespace App\Filament\Customer\Transactions;

use App\Filament\Customer\Ingestion\IngestionDisplay;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

final class TransactionFilters
{
    public static function source(string $column): Filter
    {
        return Filter::make('source')->label(__('Data source'))
            ->schema([IngestionDisplay::sourceSelect(false)->label(__('Data source'))])
            ->query(function (Builder $query, array $data) use ($column): Builder {
                $value = $data['data_source_id'] ?? null;

                return filled($value) ? $query->where($column, TransactionDisplay::filterId($value) ?? 0) : $query;
            });
    }

    public static function dates(string $name, string $label, string $column, bool $timestamp = false): Filter
    {
        return Filter::make($name)->label($label)
            ->schema([DatePicker::make('from')->label(__('transactions.from')), DatePicker::make('through')->label(__('transactions.through'))])
            ->query(function (Builder $query, array $data) use ($column, $timestamp): Builder {
                $from = TransactionDisplay::date($data['from'] ?? null);
                $through = TransactionDisplay::date($data['through'] ?? null);
                if ($from !== null) {
                    $query->where($column, '>=', $from);
                }
                if ($through !== null) {
                    if ($timestamp) {
                        $query->whereRaw($column." < CAST(? AS date) + INTERVAL '1 day'", [$through]);
                    } else {
                        $query->where($column, '<=', $through);
                    }
                }

                return $query;
            });
    }
}
