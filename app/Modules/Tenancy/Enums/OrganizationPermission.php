<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Enums;

enum OrganizationPermission: string
{
    case ViewOrganization = 'view-organization';
    case ManageOrganization = 'manage-organization';
    case ManageMembers = 'manage-members';
    case TransferOwnership = 'transfer-ownership';
    case ManageSubscription = 'manage-subscription';
    case ManageDataSources = 'manage-data-sources';
    case ManageReconciliationRules = 'manage-reconciliation-rules';
    case ViewFinancialRecords = 'view-financial-records';
    case ImportFinancialRecords = 'import-financial-records';
    case DownloadOriginalEvidence = 'download-original-evidence';
    case ExecuteReconciliation = 'execute-reconciliation';
    case InvestigateExceptions = 'investigate-exceptions';
    case ConfirmManualMatches = 'confirm-manual-matches';
    case ReverseReconciliation = 'reverse-reconciliation';
}
