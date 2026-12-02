<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Enums;

enum OrganizationRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Analyst = 'analyst';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => __('Owner'),
            self::Admin => __('Admin'),
            self::Analyst => __('Analyst'),
            self::Viewer => __('Viewer'),
        };
    }

    public function allows(OrganizationPermission $permission): bool
    {
        return match ($this) {
            self::Owner => true,
            self::Admin => match ($permission) {
                OrganizationPermission::ViewOrganization,
                OrganizationPermission::ManageOrganization,
                OrganizationPermission::ManageMembers,
                OrganizationPermission::ManageDataSources,
                OrganizationPermission::ManageReconciliationRules,
                OrganizationPermission::ViewFinancialRecords,
                OrganizationPermission::ImportFinancialRecords,
                OrganizationPermission::DownloadOriginalEvidence,
                OrganizationPermission::ExecuteReconciliation,
                OrganizationPermission::InvestigateExceptions,
                OrganizationPermission::ConfirmManualMatches,
                OrganizationPermission::ReverseReconciliation => true,
                default => false,
            },
            self::Analyst => match ($permission) {
                OrganizationPermission::ViewOrganization,
                OrganizationPermission::ViewFinancialRecords,
                OrganizationPermission::ImportFinancialRecords,
                OrganizationPermission::ExecuteReconciliation,
                OrganizationPermission::InvestigateExceptions,
                OrganizationPermission::ConfirmManualMatches => true,
                default => false,
            },
            self::Viewer => match ($permission) {
                OrganizationPermission::ViewOrganization, OrganizationPermission::ViewFinancialRecords => true,
                default => false,
            },
        };
    }

    public function canAssign(self $role): bool
    {
        return match ($this) {
            self::Owner, self::Admin => in_array($role, [self::Admin, self::Analyst, self::Viewer], true),
            self::Analyst, self::Viewer => false,
        };
    }
}
