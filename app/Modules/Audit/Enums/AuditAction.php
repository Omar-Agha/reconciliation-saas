<?php

declare(strict_types=1);

namespace App\Modules\Audit\Enums;

enum AuditAction: string
{
    case OrganizationCreated = 'organization.created';
    case OrganizationUpdated = 'organization.updated';
    case InvitationCreated = 'organization.invitation.created';
    case InvitationAccepted = 'organization.invitation.accepted';
    case InvitationRevoked = 'organization.invitation.revoked';
    case MemberRoleChanged = 'organization.member.role_changed';
    case MemberRemoved = 'organization.member.removed';
    case OwnershipTransferred = 'organization.ownership.transferred';
    case PlatformAdministratorProvisioned = 'platform.administrator.provisioned';
    case AccountEmailChanged = 'account.email.changed';
    case AccountPasswordChanged = 'account.password.changed';
    case DataSourceCreated = 'data_source.created';
    case DataSourceUpdated = 'data_source.updated';
    case DataSourceArchived = 'data_source.archived';
    case DataSourceRestored = 'data_source.restored';
    case ReconciliationConfigurationCreated = 'reconciliation.configuration.created';
    case ReconciliationConfigurationRenamed = 'reconciliation.configuration.renamed';
    case ReconciliationPolicyPublished = 'reconciliation.policy.published_and_activated';
    case ReconciliationConfigurationArchived = 'reconciliation.configuration.archived';
    case ReconciliationConfigurationReactivated = 'reconciliation.configuration.reactivated';
    case ReconciliationRunAdmitted = 'reconciliation.run.admitted';
    case ReconciliationApplyStarted = 'reconciliation.run.apply_started';
    case ReconciliationRunCancelled = 'reconciliation.run.cancelled';
    case ReconciliationMatchAccepted = 'reconciliation.match.accepted';
    case ExceptionActivity = 'exception.activity';
    case ReconciliationRunCompleted = 'reconciliation.run.completed';
    case ReconciliationRunRetried = 'reconciliation.run.retried';
    case ReconciliationRunAdopted = 'reconciliation.run.adopted';
    case TransactionSourceContractApproved = 'transaction_source_contract.approved';
    case NormalizationRequested = 'normalization.requested';
    case NormalizationRetried = 'normalization.retried';
    case NormalizationFailed = 'normalization.failed';
    case NormalizationPublished = 'normalization.published';
    case ImportBatchCreated = 'import_batch.created';
    case ImportBatchParsingStarted = 'import_batch.parsing_started';
    case ImportBatchParsed = 'import_batch.parsed';
    case ImportReprocessingStarted = 'import_batch.reprocessing_started';
    case ImportReprocessingCompleted = 'import_batch.reprocessing_completed';
    case ImportReprocessingFailed = 'import_batch.reprocessing_failed';
    case ImportReprocessingRetried = 'import_batch.reprocessing_retried';
    case ImportReprocessingCancelled = 'import_batch.reprocessing_cancelled';
    case ImportReprocessingReturnedToMapping = 'import_batch.reprocessing_returned_to_mapping';
    case ImportBatchCancelled = 'import_batch.cancelled';
    case ImportBatchFailed = 'import_batch.failed';
    case ImportBatchRetried = 'import_batch.retried';
    case MappingTemplateCreated = 'mapping_template.created';
    case MappingTemplateArchived = 'mapping_template.archived';
    case MappingVersionCreated = 'mapping_version.created';
    case ImportValidationStarted = 'import_validation.started';
    case ImportValidationCompleted = 'import_validation.completed';
    case ImportValidationFailed = 'import_validation.failed';
    case ImportBatchPrepared = 'import_batch.prepared';
    case ImportOriginalDownloaded = 'import_batch.original_downloaded';

    /** @return list<string> */
    public function metadataKeys(): array
    {
        return match ($this) {
            self::InvitationCreated => ['role'],
            self::InvitationAccepted => ['role', 'membership_id'],
            self::InvitationRevoked => ['reason'],
            self::MemberRoleChanged => ['member_user_id', 'previous_role', 'role'],
            self::MemberRemoved => ['member_user_id', 'role'],
            self::OwnershipTransferred => ['previous_owner_user_id', 'owner_user_id'],
            self::DataSourceUpdated => ['changed_fields'],
            self::ReconciliationConfigurationCreated => ['purpose_code', 'left_source_id', 'right_source_id', 'left_role', 'right_role', 'sources_confirmed'],
            self::ReconciliationPolicyPublished => [
                'version_id', 'version_number', 'previous_version_id', 'policy_schema_version', 'strategy_code', 'strategy_version',
                'amount_basis', 'unit_policy', 'reference_policy', 'cardinality', 'direction_mask', 'max_forward_days',
            ],
            self::ReconciliationConfigurationArchived, self::ReconciliationConfigurationReactivated => ['version_id'],
            self::ReconciliationRunAdmitted => [
                'configuration_id', 'configuration_version_id', 'purpose_code', 'left_source_id', 'right_source_id',
                'left_cutoff', 'right_cutoff', 'allocation_revision', 'membership_id', 'role', 'strategy_version',
                'engine_version', 'projection_edition', 'limit_version',
            ],
            self::ReconciliationApplyStarted, self::ReconciliationRunCancelled => ['purpose_code', 'membership_id', 'role'],
            self::ReconciliationMatchAccepted => [
                'run_id', 'purpose_code', 'left_transaction_id', 'right_transaction_id', 'allocation_revision',
                'configuration_version_id', 'strategy_version', 'engine_version', 'membership_id', 'role', 'outcome',
            ],
            self::ExceptionActivity => ['case_id', 'occurrence_id', 'version', 'operation', 'membership_id', 'role', 'reason_code', 'run_id', 'match_id'],
            self::ReconciliationRunCompleted => ['purpose_code', 'left_count', 'right_count', 'accepted_count', 'withheld_count', 'membership_id', 'role'],
            self::ReconciliationRunRetried, self::ReconciliationRunAdopted => [
                'purpose_code', 'previous_actor_id', 'previous_membership_id', 'actor_id', 'membership_id', 'role', 'revision', 'previous_failure',
            ],
            self::TransactionSourceContractApproved => ['data_source_id', 'identity_mode', 'contract_version'],
            self::NormalizationRequested => ['data_source_id', 'import_batch_id', 'validation_id', 'work_revision', 'normalizer_version', 'catalog_version'],
            self::NormalizationRetried => ['work_revision'],
            self::NormalizationFailed => ['work_revision', 'failure_code'],
            self::NormalizationPublished => ['work_revision', 'materialized_count', 'observed_count', 'conflict_count', 'rejected_count'],
            self::ImportBatchParsingStarted => ['parser_version'],
            self::ImportBatchParsed => ['parser_version', 'record_count'],
            self::ImportReprocessingStarted => ['request_id', 'base_revision', 'work_revision', 'workflow_revision', 'reason', 'parser_version'],
            self::ImportReprocessingCompleted => ['request_id', 'base_revision', 'work_revision', 'parser_version', 'record_count'],
            self::ImportReprocessingFailed => ['request_id', 'base_revision', 'work_revision', 'failure_code'],
            self::ImportReprocessingRetried, self::ImportReprocessingCancelled, self::ImportReprocessingReturnedToMapping => ['request_id', 'base_revision', 'work_revision'],
            self::ImportBatchFailed, self::ImportValidationFailed => ['failure_code'],
            self::MappingVersionCreated => ['version_number'],
            self::ImportValidationStarted => ['revision', 'validator_version'],
            self::ImportValidationCompleted => ['status', 'inspected', 'valid', 'invalid', 'blocking_errors', 'warnings'],
            self::ImportBatchPrepared, self::ImportBatchRetried, self::ImportBatchCancelled => ['validation_id'],
            default => [],
        };
    }
}
