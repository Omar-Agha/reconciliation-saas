<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** @extends Factory<Organization> */
final class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['name' => fake()->company()];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Organization $organization): void {
            $organization->memberships()->create([
                'user_id' => User::factory()->create()->id,
                'role' => OrganizationRole::Owner,
            ]);
        });
    }

    public function create($attributes = [], ?Model $parent = null)
    {
        return DB::transaction(fn () => parent::create($attributes, $parent));
    }
}
