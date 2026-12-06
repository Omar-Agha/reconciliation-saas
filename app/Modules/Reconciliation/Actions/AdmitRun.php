<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Models\Configuration;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Reconciliation\Runs\RunSemantics;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Queries\PublishedInputs;
use App\Modules\Transactions\Queries\SourcePublicationGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class AdmitRun
{
    public function __construct(
        private RunAuthority $authority,
        private SourcePublicationGuard $publication,
        private PublishedInputs $inputs,
        private CurrencyCatalog $currencies,
        private RecordAuditEvent $audit,
    ) {}

    public function execute(User $actor, RunRequest $request): RunDetails
    {
        return $this->authority->mutate($actor, function (Organization $organization, User $member, OrganizationMembership $membership) use ($request): RunDetails {
            $requests = ReconciliationRun::query()->where('organization_id', $organization->id)
                ->where('initiated_by_user_id', $member->id)->where('request_uuid', $request->requestUuid);

            $existing = (clone $requests)->first();
            if ($existing !== null) {
                return $this->replay($existing, $request);
            }

            $configurations = Configuration::query()->where('organization_id', $organization->id);
            // The first read supplies immutable lock keys. Status and active version are read under the later lock.
            $scope = (clone $configurations)->findOrFail($request->configurationId);
            $sources = $this->publication->lockPair($member, $scope->left_source_id, $scope->right_source_id);
            $purpose = DB::table('reconciliation_purposes')->where('organization_id', $organization->id)
                ->where('purpose_code', $scope->purpose_code->value);
            if ((clone $purpose)->sharedLock()->first(['purpose_code']) === null) {
                throw new LogicException('Missing scoped reconciliation purpose.');
            }
            $configuration = $configurations->sharedLock()->findOrFail($scope->id);

            $existing = (clone $requests)->first();
            if ($existing !== null) {
                return $this->replay($existing, $request);
            }
            if ($request->currencyCode !== null && ! $this->currencies->supportsCode($request->currencyCode)) {
                throw ValidationException::withMessages(['currency_code' => __('Choose a supported currency.')]);
            }
            if ($configuration->status !== ConfigurationStatus::Active || $configuration->active_version_id === null) {
                throw ValidationException::withMessages(['configuration' => __('Choose an active reconciliation configuration.')]);
            }
            $left = $sources[$configuration->left_source_id];
            $right = $sources[$configuration->right_source_id];
            if (! $left['active'] || ! $right['active'] || ! $configuration->left_role->accepts($left['classification'])
                || ! $configuration->right_role->accepts($right['classification'])) {
                throw ValidationException::withMessages(['sources' => __('Select active sources suitable for their declared roles.')]);
            }

            $version = $configuration->activeVersion()->where('organization_id', $organization->id)
                ->where('configuration_id', $configuration->id)->firstOrFail();
            $policy = $version->policy()->attributes();
            $revision = $purpose->value('allocation_revision');
            $boundary = $this->inputs->capture($member, $configuration->left_source_id, $configuration->right_source_id);
            $pins = [
                'organization_id' => $organization->id,
                'configuration_id' => $configuration->id,
                'configuration_version_id' => $version->id,
                'purpose_code' => $configuration->purpose_code->value,
                'left_source_id' => $configuration->left_source_id,
                'right_source_id' => $configuration->right_source_id,
                'left_role' => $configuration->left_role->value,
                'right_role' => $configuration->right_role->value,
                'left_cutoff' => $boundary->sourceSequences[$configuration->left_source_id],
                'right_cutoff' => $boundary->sourceSequences[$configuration->right_source_id],
                'allocation_revision' => $revision,
                'left_from' => $request->leftFrom,
                'left_through' => $request->leftThrough,
                'right_from' => $request->rightFrom,
                'right_through' => $request->rightThrough,
                'currency_code' => $request->currencyCode,
                'strategy_version' => $policy['strategy_version'],
                'engine_version' => RunSemantics::ENGINE_VERSION,
                'projection_edition' => PublishedInputs::PROJECTION_EDITION,
                'limit_version' => RunSemantics::LIMIT_VERSION,
                'initiated_by_user_id' => $member->id,
                'initiated_membership_id' => $membership->id,
                'initiated_role' => $membership->role->value,
                'request_uuid' => $request->requestUuid,
                'request_fingerprint' => $request->fingerprint(),
            ];
            $inserted = DB::table('reconciliation_runs')->insertOrIgnore($pins);
            $run = $requests->firstOrFail();
            if ($inserted === 0) {
                return $this->replay($run, $request);
            }

            $this->audit->execute(AuditAction::ReconciliationRunAdmitted, $run, $member, $organization, [
                ...$pins, 'membership_id' => $membership->id, 'role' => $membership->role->value,
            ]);

            return RunDetails::fromRun($run);
        });
    }

    private function replay(ReconciliationRun $run, RunRequest $request): RunDetails
    {
        if (! hash_equals($run->request_fingerprint, $request->fingerprint())) {
            throw ValidationException::withMessages(['request_uuid' => __('This request ID was already used for a different reconciliation scope.')]);
        }

        return RunDetails::fromRun($run);
    }
}
