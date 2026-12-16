<?php

declare(strict_types=1);

namespace App\Filament\Customer\Exceptions;

use App\Filament\Customer\Resources\ExceptionCaseResource;
use Filament\Resources\Pages\ListRecords;

final class ListExceptionCases extends ListRecords
{
    protected static string $resource = ExceptionCaseResource::class;
}
