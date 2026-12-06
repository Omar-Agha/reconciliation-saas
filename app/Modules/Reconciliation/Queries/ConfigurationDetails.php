<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;

/** @phpstan-type SourceDetails array{id:int,name:string,role:SourceRole,classification:DataSourceClassification,archived:bool,roleCompatible:bool} */
final readonly class ConfigurationDetails
{
    /**
     * @param  SourceDetails  $left
     * @param  SourceDetails  $right
     */
    public function __construct(
        public int $id,
        public string $name,
        public ReconciliationPurpose $purpose,
        public ConfigurationStatus $status,
        public array $left,
        public array $right,
        public ?PolicyVersion $activePolicy,
    ) {}

    /** @return SourceDetails */
    public static function source(DataSource $source, SourceRole $role): array
    {
        return [
            'id' => $source->id,
            'name' => $source->name,
            'role' => $role,
            'classification' => $source->classification,
            'archived' => ! $source->isActive(),
            'roleCompatible' => $role->accepts($source->classification),
        ];
    }
}
