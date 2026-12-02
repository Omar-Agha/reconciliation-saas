<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DataSource> */
final class DataSourceFactory extends Factory
{
    protected $model = DataSource::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->company(),
            'classification' => DataSourceClassification::Other,
        ];
    }
}
