<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Models\User;
use App\Modules\Reconciliation\Models\Configuration;
use App\Modules\Reconciliation\Models\ConfigurationVersion;
use App\Modules\Reconciliation\ReconciliationAccess;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use LogicException;

final readonly class Configurations
{
    public function __construct(private ReconciliationAccess $access) {}

    /** @return list<ConfigurationDetails> */
    public function page(User $actor, int $afterId = 0, int $limit = 50): array
    {
        $scope = $this->scope($actor);
        $this->validatePage($afterId, $limit);

        return $this->withDetails($scope)->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()
            ->map($this->details(...))->values()->all();
    }

    public function find(User $actor, int $configurationId): ConfigurationDetails
    {
        return $this->details($this->withDetails($this->scope($actor))->findOrFail($configurationId));
    }

    public function activePolicy(User $actor, int $configurationId): ?PolicyVersion
    {
        return $this->find($actor, $configurationId)->activePolicy;
    }

    /** @return list<PolicyVersion> */
    public function versions(User $actor, int $configurationId, int $afterVersion = 0, int $limit = 50): array
    {
        $configuration = $this->scope($actor)->findOrFail($configurationId);
        $this->validatePage($afterVersion, $limit);

        return $this->versionScope($configuration)->where('version_number', '>', $afterVersion)
            ->orderBy('version_number')->limit($limit)->get()->map(PolicyVersion::fromVersion(...))->values()->all();
    }

    public function version(User $actor, int $configurationId, int $versionNumber): PolicyVersion
    {
        $configuration = $this->scope($actor)->findOrFail($configurationId);

        return PolicyVersion::fromVersion($this->versionScope($configuration)->where('version_number', $versionNumber)->firstOrFail());
    }

    /** @return Builder<Configuration> */
    private function scope(User $actor): Builder
    {
        return Configuration::query()->where('organization_id', $this->access->organizationForRead($actor));
    }

    /**
     * @param  Builder<Configuration>  $query
     * @return Builder<Configuration>
     */
    private function withDetails(Builder $query): Builder
    {
        return $query->with([
            'leftSource:id,organization_id,name,classification,archived_at',
            'rightSource:id,organization_id,name,classification,archived_at',
            'activeVersion',
        ]);
    }

    /** @return Builder<ConfigurationVersion> */
    private function versionScope(Configuration $configuration): Builder
    {
        return ConfigurationVersion::query()->where('organization_id', $configuration->organization_id)
            ->where('configuration_id', $configuration->id);
    }

    private function details(Configuration $configuration): ConfigurationDetails
    {
        // The composite foreign keys bind each eager-loaded relationship to this configuration's scope.
        $left = $configuration->leftSource;
        $right = $configuration->rightSource;
        if ($left === null || $right === null) {
            throw new LogicException('Missing reconciliation source.');
        }

        return new ConfigurationDetails(
            $configuration->id,
            $configuration->name,
            $configuration->purpose_code,
            $configuration->status,
            ConfigurationDetails::source($left, $configuration->left_role),
            ConfigurationDetails::source($right, $configuration->right_role),
            $configuration->activeVersion === null ? null : PolicyVersion::fromVersion($configuration->activeVersion),
        );
    }

    private function validatePage(int $after, int $limit): void
    {
        if ($after < 0 || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Invalid reconciliation page bounds.');
        }
    }
}
