<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\MappingTemplateResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\MappingTemplateResource;
use App\Models\User;
use App\Modules\Ingestion\Actions\ManageMappingTemplates;
use App\Modules\Ingestion\Models\MappingTemplate;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class CreateMappingTemplate extends CreateRecord
{
    protected static string $resource = MappingTemplateResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): MappingTemplate
    {
        try {
            return app(CustomerAccess::class)->run(fn (User $actor): MappingTemplate => app(ManageMappingTemplates::class)
                ->create($actor, (int) $data['data_source_id'], $data['name']));
        } catch (ValidationException $exception) {
            $messages = $exception->errors();
            if (isset($messages['source'])) {
                $messages['data_source_id'] = $messages['source'];
            }
            throw ValidationException::withMessages(Arr::prependKeysWith($messages, 'data.'));
        }
    }
}
