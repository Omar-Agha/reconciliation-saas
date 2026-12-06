<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Models\Configuration;
use App\Modules\Reconciliation\Models\ConfigurationVersion;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Reconciliation\Queries\PolicyVersion;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ManageConfigurations
{
    public function __construct(private ReconciliationAccess $access, private RecordAuditEvent $audit) {}

    public function createDraft(
        User $actor,
        string $name,
        ReconciliationPurpose $purpose,
        int $leftSourceId,
        SourceRole $leftRole,
        int $rightSourceId,
        SourceRole $rightRole,
        bool $confirmedIndependentSourcesAndRoles,
    ): int {
        try {
            return $this->access->mutate($actor, function (Organization $organization, User $member) use (
                $name, $purpose, $leftSourceId, $leftRole, $rightSourceId, $rightRole, $confirmedIndependentSourcesAndRoles,
            ): int {
                if (! $confirmedIndependentSourcesAndRoles || $leftRole !== $purpose->leftRole() || $rightRole !== $purpose->rightRole()) {
                    throw ValidationException::withMessages(['sources' => __('Confirm the independence and required roles of both sources.')]);
                }

                $this->lockAvailableSources($organization->id, $leftSourceId, $leftRole, $rightSourceId, $rightRole);

                DB::table('reconciliation_purposes')->insertOrIgnore([
                    'organization_id' => $organization->id,
                    'purpose_code' => $purpose->value,
                ]);

                $configuration = new Configuration;
                $configuration->forceFill([
                    'organization_id' => $organization->id,
                    'purpose_code' => $purpose,
                    'left_source_id' => $leftSourceId,
                    'right_source_id' => $rightSourceId,
                    'left_role' => $leftRole,
                    'right_role' => $rightRole,
                    'name' => $this->name($name),
                    'created_by_user_id' => $member->id,
                ])->save();

                $this->audit->execute(AuditAction::ReconciliationConfigurationCreated, $configuration, $member, $organization, [
                    'purpose_code' => $purpose->value,
                    'left_source_id' => $leftSourceId,
                    'right_source_id' => $rightSourceId,
                    'left_role' => $leftRole->value,
                    'right_role' => $rightRole->value,
                    'sources_confirmed' => true,
                ]);

                return $configuration->id;
            });
        } catch (UniqueConstraintViolationException $failure) {
            if (! str_contains((string) ($failure->errorInfo[2] ?? ''), '"reconciliation_configuration_pair_unique"')) {
                throw $failure;
            }

            throw ValidationException::withMessages(['sources' => __('This source pair already has a configuration for this purpose.')]);
        }
    }

    public function rename(User $actor, int $configurationId, string $name): void
    {
        $this->access->mutate($actor, function (Organization $organization, User $member) use ($configurationId, $name): void {
            $configuration = $this->find($organization->id, $configurationId, lock: true);
            $configuration->name = $this->name($name);
            if ($configuration->isDirty('name')) {
                $configuration->save();
                $this->audit->execute(AuditAction::ReconciliationConfigurationRenamed, $configuration, $member, $organization);
            }
        });
    }

    public function publishAndActivate(User $actor, int $configurationId, MatchingPolicy $policy): PolicyVersion
    {
        return $this->access->mutate($actor, function (Organization $organization, User $member) use ($configurationId, $policy): PolicyVersion {
            $configuration = $this->findWithAvailableSources($organization->id, $configurationId);
            if ($configuration->status === ConfigurationStatus::Archived) {
                throw ValidationException::withMessages(['configuration' => __('Reactivate this configuration before publishing a policy.')]);
            }

            $previous = $this->activeVersion($configuration);
            if ($previous !== null && $previous->policy()->attributes() === $policy->attributes()) {
                return PolicyVersion::fromVersion($previous);
            }

            $version = new ConfigurationVersion;
            $version->forceFill([
                ...$policy->attributes(),
                'organization_id' => $organization->id,
                'configuration_id' => $configuration->id,
                'version_number' => $previous === null ? 1 : $previous->version_number + 1,
                'published_by_user_id' => $member->id,
            ])->save();

            $configuration->forceFill(['status' => ConfigurationStatus::Active, 'active_version_id' => $version->id])->save();
            $this->audit->execute(AuditAction::ReconciliationPolicyPublished, $configuration, $member, $organization, [
                ...$policy->attributes(),
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'previous_version_id' => $previous?->id,
            ]);

            return PolicyVersion::fromVersion($version->refresh());
        });
    }

    public function archive(User $actor, int $configurationId): void
    {
        $this->access->mutate($actor, function (Organization $organization, User $member) use ($configurationId): void {
            $configuration = $this->find($organization->id, $configurationId, lock: true);
            if ($configuration->status === ConfigurationStatus::Draft) {
                throw ValidationException::withMessages(['configuration' => __('Publish a policy before archiving this configuration.')]);
            }
            if ($configuration->status === ConfigurationStatus::Active) {
                $configuration->status = ConfigurationStatus::Archived;
                $configuration->save();
                $this->audit->execute(AuditAction::ReconciliationConfigurationArchived, $configuration, $member, $organization, [
                    'version_id' => $configuration->active_version_id,
                ]);
            }
        });
    }

    public function reactivate(User $actor, int $configurationId): void
    {
        $this->access->mutate($actor, function (Organization $organization, User $member) use ($configurationId): void {
            $configuration = $this->findWithAvailableSources($organization->id, $configurationId);
            $version = $this->activeVersion($configuration);
            if ($version === null) {
                throw ValidationException::withMessages(['configuration' => __('Publish a policy to activate this draft configuration.')]);
            }
            $version->policy();

            if ($configuration->status === ConfigurationStatus::Archived) {
                $configuration->status = ConfigurationStatus::Active;
                $configuration->save();
                $this->audit->execute(AuditAction::ReconciliationConfigurationReactivated, $configuration, $member, $organization, [
                    'version_id' => $version->id,
                ]);
            }
        });
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if (! preg_match('/\A[^\p{Cc}]{1,120}\z/u', $name) || ! preg_match('/\S/u', $name)) {
            throw ValidationException::withMessages(['name' => __('Enter a configuration name of up to 120 characters.')]);
        }

        return $name;
    }

    private function find(int $organizationId, int $configurationId, bool $lock = false): Configuration
    {
        $query = Configuration::query()->where('organization_id', $organizationId);
        if ($lock) {
            $query->lock('for no key update');
        }

        return $query->findOrFail($configurationId);
    }

    private function findWithAvailableSources(int $organizationId, int $configurationId): Configuration
    {
        $configuration = $this->find($organizationId, $configurationId);
        $this->lockAvailableSources(
            $organizationId, $configuration->left_source_id, $configuration->left_role,
            $configuration->right_source_id, $configuration->right_role,
        );

        return $this->find($organizationId, $configurationId, lock: true);
    }

    private function activeVersion(Configuration $configuration): ?ConfigurationVersion
    {
        if ($configuration->active_version_id === null) {
            return null;
        }

        return $configuration->activeVersion()->where('organization_id', $configuration->organization_id)
            ->where('configuration_id', $configuration->id)->firstOrFail();
    }

    private function lockAvailableSources(int $organizationId, int $leftId, SourceRole $leftRole, int $rightId, SourceRole $rightRole): void
    {
        if ($leftId === $rightId) {
            throw ValidationException::withMessages(['sources' => __('Select two distinct sources.')]);
        }

        $sources = DataSource::query()->where('organization_id', $organizationId)->whereIn('id', [$leftId, $rightId])
            ->orderBy('id')->sharedLock()->get()->keyBy('id');

        foreach ([$leftId => $leftRole, $rightId => $rightRole] as $sourceId => $role) {
            $source = $sources->get($sourceId);
            if ($source === null || ! $source->isActive() || ! $role->accepts($source->classification)) {
                throw ValidationException::withMessages(['sources' => __('Select active sources suitable for their declared roles.')]);
            }
        }
    }
}
